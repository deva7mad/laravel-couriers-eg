<?php

namespace Deva7mad\LaravelCouriersEg\Tests;

use Deva7mad\LaravelCouriersEg\CarrierManager;
use Deva7mad\LaravelCouriersEg\Carriers\SpeedafProvider;
use Deva7mad\LaravelCouriersEg\Contracts\ShippingProvider;
use Deva7mad\LaravelCouriersEg\Data\ShipmentRequest;
use Deva7mad\LaravelCouriersEg\Enums\Carrier;
use Deva7mad\LaravelCouriersEg\Enums\TrackingStatus;
use Deva7mad\LaravelCouriersEg\Exceptions\CarrierException;
use Deva7mad\LaravelCouriersEg\Money;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Speedaf's open API as the adapter speaks it: the docs' own signing and DES example, the encrypted
 * envelope out and back, booking, the label, tracking by waybill, cancelling, and Speedaf's refusals.
 */
class SpeedafProviderTest extends TestCase
{
    private const API = 'https://speedaf.test';

    private const SECRET = 'uYMGr8eU';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'couriers-eg.carriers.speedaf.sandbox.base_url' => self::API,
            'couriers-eg.carriers.speedaf.sandbox.app_code' => '11111111',
            'couriers-eg.carriers.speedaf.sandbox.secret_key' => self::SECRET,
            'couriers-eg.carriers.speedaf.sandbox.customer_code' => '860002',
            'couriers-eg.carriers.speedaf.sandbox.platform_source' => 'hh',
            'couriers-eg.carriers.speedaf.sender' => ['name' => 'Home Hub', 'phone' => '01111111111', 'address' => '1 Tahrir Sq', 'area' => 'Downtown', 'city' => 'Cairo', 'governorate' => 'Cairo'],
        ]);
        Http::preventStrayRequests();
    }

    public function test_signing_and_encryption_reproduce_the_docs_examples(): void
    {
        // index.html §2.1.2: timestamp 1626145617859, secretKey 12345678, data "123456"
        $sign = SpeedafProvider::sign('1626145617859', '12345678', '123456');
        $this->assertSame('905f4a332552cd980967b11e96ce7592', $sign);
        $this->assertSame(
            '1XO9yaijPlrZAgwMB7UcHGmYUGAhaI0G3F7FmgUsAxI0TF/ymaH9qjH5potyFLDibx0CK+2J/L+fR+Qy5O0sWA==',
            SpeedafProvider::encrypt(json_encode(['data' => '123456', 'sign' => $sign]), '12345678'),
        );
        // new/query_order.html: {"mailNoList":["47234208672823"]}, uYMGr8eU, 1649823785567
        $this->assertSame('9a032a6baf9a6884b695382eb1d1e79f', SpeedafProvider::sign('1649823785567', 'uYMGr8eU', '{"mailNoList":["47234208672823"]}'));
        $this->assertSame('{"a":"ب"}', SpeedafProvider::decrypt(SpeedafProvider::encrypt('{"a":"ب"}', self::SECRET), self::SECRET));
    }

    public function test_a_booking_sends_a_signed_encrypted_order_and_reads_the_waybill(): void
    {
        Http::fake([self::API.'/open-api/express/order/createOrder*' => $this->answer(['billCode' => '47254200540551', 'customerOrderNo' => 'ORD-1-1', 'success' => true, 'message' => 'success'])]);

        $booked = $this->speedaf()->createShipment($this->request());

        $this->assertSame(['ORD-1-1', '47254200540551'], [$booked->externalId, $booked->trackingNumber]);
        Http::assertSent(function (Request $r) {
            [$order, $signed] = $this->opened($r);

            return str_starts_with($r->url(), self::API.'/open-api/express/order/createOrder?appCode=11111111&timestamp=')
                && $signed
                && $order['customOrderNo'] === 'ORD-1-1'
                && $order['customerCode'] === '860002'
                && $order['platformSource'] === 'hh'
                && $order['acceptCountryCode'] === 'EG'
                && $order['acceptProvinceName'] === 'Damietta'
                && $order['acceptCityName'] === 'Ras El Bar'
                && $order['acceptDistrictName'] === 'Ras El Bar'
                && $order['acceptMobile'] === '+201000000000'
                && $order['codFee'] === 475
                && $order['currencyType'] === 'EGP'
                && $order['insurePrice'] === 400
                && $order['parcelWeight'] === 1.5
                && $order['isAllowOpen'] === 1
                && str_starts_with($order['remark'], 'FRAGILE')
                && $order['sendName'] === 'Home Hub'
                && $order['itemList'][0]['blInsure'] === 1
                && $order['itemList'][0]['goodsQTY'] === 2;
        });
    }

    public function test_a_refused_booking_reaches_the_admin_with_speedafs_reason(): void
    {
        Http::fake([self::API.'/open-api/express/order/createOrder*' => Http::response(['success' => false, 'error' => ['code' => '60004', 'message' => 'signature error']])]);

        try {
            $this->speedaf()->createShipment($this->request());
            $this->fail('A Speedaf error must be refused.');
        } catch (CarrierException $e) {
            $this->assertSame([false, 'carrier_refused'], [$e->transient, $e->errorCode]);
            $this->assertStringContainsString('signature error', $e->getMessage());
        }
    }

    public function test_an_order_speedaf_did_not_create_is_refused_with_its_message(): void
    {
        Http::fake([self::API.'/open-api/express/order/createOrder*' => $this->answer(['customerOrderNo' => 'ORD-1-1', 'success' => false, 'message' => 'Create order failed.'])]);

        $this->expectExceptionMessage('Create order failed.');

        $this->speedaf()->createShipment($this->request());
    }

    public function test_the_label_is_the_pdf_speedaf_hosts(): void
    {
        Http::fake([self::API.'/open-api/express/order/print*' => $this->answer([
            'urls' => ['http://apis.speedaf.com/open-api/storage/waybill/2021/7/47134208558355.pdf'],
            'orderLabels' => [['waybillNo' => '86254200001257', 'labelUrl' => 'http://apis.speedaf.com/open-api/storage/waybill/2021/7/47134208558355.pdf', 'labelBase64' => '']],
        ])]);

        $label = $this->speedaf()->getLabel('86254200001257', null);

        $this->assertSame([null, 'http://apis.speedaf.com/open-api/storage/waybill/2021/7/47134208558355.pdf'], [$label->contents, $label->url]);
        Http::assertSent(fn (Request $r) => $this->opened($r)[0] === ['waybillNoList' => ['86254200001257'], 'labelType' => 5]);
    }

    public function test_tracking_maps_the_latest_action(): void
    {
        Http::fake([self::API.'/open-api/express/track/query*' => $this->answer([[
            'mailNo' => '86254200001257',
            'tracks' => [
                ['mailNo' => '86254200001257', 'action' => '1', 'subAction' => '1', 'actionName' => '已揽收', 'msgEng' => 'Parcel scanned by site', 'time' => '2021-05-05 21:27:34', 'timezone' => 8],
                ['mailNo' => '86254200001257', 'action' => '5', 'subAction' => '5', 'actionName' => '已签收', 'msgEng' => 'Delivered', 'time' => '2021-05-07 10:02:11', 'timezone' => 8],
            ],
        ]])]);

        $update = $this->speedaf()->track('86254200001257', null);

        $this->assertSame(['5', TrackingStatus::Delivered, 'Delivered'], [$update->carrierStatus, $update->status, $update->note]);
        Http::assertSent(fn (Request $r) => $this->opened($r)[0] === ['mailNoList' => ['86254200001257']]);
        $this->assertSame(TrackingStatus::Returning, SpeedafProvider::mapStatus('-710'));
        $this->assertSame(TrackingStatus::Unknown, SpeedafProvider::mapStatus('999'));
    }

    public function test_cancelling_names_the_waybill_and_a_per_waybill_refusal_is_not_retried(): void
    {
        Http::fake([self::API.'/open-api/express/order/cancelOrder*' => Http::sequence()
            ->push(['success' => true, 'error' => null, 'data' => SpeedafProvider::encrypt(json_encode([['billCode' => '47233200734712', 'success' => true]]), self::SECRET)])
            ->push(['success' => true, 'error' => null, 'data' => SpeedafProvider::encrypt(json_encode([['billCode' => '47233200734710', 'success' => false, 'message' => 'Order not exists']]), self::SECRET)]),
        ]);

        $this->speedaf()->cancel('47233200734712', null);

        Http::assertSent(fn (Request $r) => ($this->opened($r)[0][0] ?? null) === ['customerCode' => '860002', 'billCode' => '47233200734712', 'cancelReason' => 'Cancelled by merchant']);
        $this->expectExceptionMessage('Order not exists');
        $this->speedaf()->cancel('47233200734710', null);
    }

    public function test_webhooks_are_refused_while_their_authentication_is_undocumented(): void
    {
        $request = \Illuminate\Http\Request::create('/webhook', 'POST', [], [], [], [], json_encode([['mailNo' => '1', 'action' => '5']]));

        $this->assertFalse($this->speedaf()->verifyWebhook($request));
        $this->assertSame([], $this->speedaf()->parseWebhook($request));
    }

    private function speedaf(): ShippingProvider
    {
        return app(CarrierManager::class)->carrier(Carrier::Speedaf);
    }

    /** A successful answer: `data` DES-encrypted, as Speedaf sends it. */
    private function answer(array $data): PromiseInterface
    {
        return Http::response(['success' => true, 'data' => SpeedafProvider::encrypt(json_encode($data, JSON_UNESCAPED_UNICODE), self::SECRET)]);
    }

    /**
     * The business data a request carried, and whether its sign matches the timestamp in its URL.
     *
     * @return array{0: array<int|string, mixed>, 1: bool}
     */
    private function opened(Request $r): array
    {
        $envelope = json_decode((string) SpeedafProvider::decrypt($r->body(), self::SECRET), true);
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);

        return [json_decode($envelope['data'], true), SpeedafProvider::sign((string) $query['timestamp'], self::SECRET, $envelope['data']) === $envelope['sign']];
    }

    private function request(): ShipmentRequest
    {
        return new ShipmentRequest(
            reference: 'ORD-1-1', receiverName: 'Layla', receiverPhone: '+201000000000', receiverSecondPhone: null, receiverEmail: null,
            addressLine: '12 Nile St', building: '4', floor: '2', apartment: null, area: null, city: 'Damietta', governorate: 'damietta',
            latitude: null, longitude: null, description: '2 × Vase', pieces: 2,
            cashOnDelivery: Money::of(47500, 'EGP'), declaredValue: Money::of(40000, 'EGP'), fragile: true, insure: true,
            waybillNote: 'FRAGILE - GLASS', locality: 'Ras El Bar', weightGrams: 1500, allowOpen: true,
        );
    }
}
