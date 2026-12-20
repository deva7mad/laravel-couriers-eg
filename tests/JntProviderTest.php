<?php

namespace Deva7mad\LaravelCouriersEg\Tests;

use Carbon\CarbonImmutable;
use Deva7mad\LaravelCouriersEg\CarrierManager;
use Deva7mad\LaravelCouriersEg\Carriers\BostaProvider;
use Deva7mad\LaravelCouriersEg\Contracts\TracksHistory;
use Deva7mad\LaravelCouriersEg\Data\ShipmentRequest;
use Deva7mad\LaravelCouriersEg\Enums\Carrier;
use Deva7mad\LaravelCouriersEg\Enums\TrackingStatus;
use Deva7mad\LaravelCouriersEg\Exceptions\CarrierException;
use Deva7mad\LaravelCouriersEg\Money;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

/**
 * J&T's sandbox counts a call toward joint debugging only with the account's `?uuid=` from its Sandbox
 * Mgt page; calls carry it when JNT_SANDBOX_UUID is set and stay plain without it. Orders carry the full
 * sender (refused before sending when incomplete), the collection window, the branch, the place J&T's
 * names were resolved to, and the open-before-accepting instruction in the remark, within J&T's lengths.
 */
class JntProviderTest extends TestCase
{
    private const API = 'https://demoopenapi.jtjms-eg.com/webopenplatformapi/api';

    private const SENDER = ['name' => 'Lbeet', 'phone' => '+20 100 000 0000', 'governorate' => 'دمياط', 'city' => 'الزرقا', 'area' => 'ميت الخولي عبد الله', 'address' => '1 Main St'];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'couriers-eg.carriers.jnt.by_hand' => false,
            'couriers-eg.carriers.jnt.sandbox.base_url' => self::API,
            'couriers-eg.carriers.jnt.sandbox.api_account' => 'acct',
            'couriers-eg.carriers.jnt.sandbox.private_key' => 'key',
        ]);
        Http::preventStrayRequests();
    }

    public function test_sandbox_calls_carry_the_accounts_uuid_for_joint_debugging(): void
    {
        config(['couriers-eg.carriers.jnt.sandbox.uuid' => 'd926331eec8441d89849018d7d0f2a4a']);
        Http::fake([self::API.'/logistics/trace*' => Http::response(['code' => '1', 'msg' => 'success', 'data' => [['billCode' => 'JT1', 'details' => []]]])]);

        app(CarrierManager::class)->carrier(Carrier::Jnt)->track('JT1', null);

        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/logistics/trace?uuid=d926331eec8441d89849018d7d0f2a4a'
            && $request->hasHeader('apiAccount', 'acct') && str_contains($request['bizContent'], 'JT1'));
    }

    public function test_without_a_uuid_the_address_stays_plain(): void
    {
        Http::fake([self::API.'/logistics/trace' => Http::response(['code' => '1', 'msg' => 'success', 'data' => [['billCode' => 'JT1', 'details' => []]]])]);

        app(CarrierManager::class)->carrier(Carrier::Jnt)->track('JT1', null);

        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/logistics/trace');
    }

    /** J&T's sandbox refuses an order without payType ("Pay type error") and a print without printSize. */
    public function test_an_order_carries_the_pay_type_and_a_print_the_label_size(): void
    {
        $this->configureOrders();
        Http::fake([
            self::API.'/order/addOrder' => Http::response(['code' => '1', 'msg' => 'success', 'data' => ['billCode' => 'UEG1']]),
            self::API.'/order/printOrder' => Http::response(['code' => '1', 'msg' => 'success', 'data' => ['billCode' => 'UEG1', 'base64EncodeContent' => base64_encode('%PDF-1.4')]]),
        ]);
        $jnt = app(CarrierManager::class)->carrier(Carrier::Jnt);

        $booked = $jnt->createShipment(new ShipmentRequest('ORD-1', 'Mona', '01011112222', null, null, '10 Abbas El Akkad', null, null, null, 'Nasr City', 'Cairo', 'Cairo', null, null,
            'Vase', 1, Money::of(10000), Money::of(10000), true, false, 'FRAGILE'));
        $label = $jnt->getLabel($booked->trackingNumber, $booked->externalId);

        $this->assertSame('UEG1', $booked->trackingNumber);
        $this->assertSame('%PDF-1.4', $label->contents);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/order/addOrder') && json_decode($request['bizContent'], true)['payType'] === 'PP_PM');
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/order/printOrder') && json_decode($request['bizContent'], true)['printSize'] === '1'
            && json_decode($request['bizContent'], true)['printCod'] === 1);
    }

    public function test_a_booking_carries_the_full_sender_the_resolved_destination_the_collection_window_and_the_branch(): void
    {
        $this->configureOrders(['couriers-eg.carriers.jnt.sandbox.network' => 'DMT001']);
        Http::fake([self::API.'/order/addOrder' => Http::response(['code' => '1', 'msg' => 'success', 'data' => ['billCode' => 'UEG2', 'sumFreight' => '62.70', 'sortingCode' => '20,C01-01,001']])]);

        $booked = app(CarrierManager::class)->carrier(Carrier::Jnt)->createShipment($this->request(
            allowOpen: true,
            destination: ['prov' => 'Damietta', 'city' => 'Kafr Saad', 'area' => 'Kafr Saad'],
            collectFrom: CarbonImmutable::parse('2026-12-16 08:00:00', 'Africa/Cairo'),
            collectUntil: CarbonImmutable::parse('2026-12-16 15:00:00', 'Africa/Cairo'),
        ));

        $this->assertSame(6270, $booked->cost?->minor);
        $this->assertSame('20,C01-01,001', $booked->sortingCode);
        Http::assertSent(function (Request $request) {
            $biz = json_decode($request['bizContent'], true);

            return $biz['sender'] === ['name' => 'Lbeet', 'mobile' => '01000000000', 'phone' => '01000000000', 'countryCode' => 'EGY', 'prov' => 'دمياط', 'city' => 'الزرقا', 'area' => 'ميت الخولي عبد الله', 'street' => '1 Main St']
                && [$biz['receiver']['prov'], $biz['receiver']['city'], $biz['receiver']['area']] === ['Damietta', 'Kafr Saad', 'Kafr Saad']
                && $biz['receiver']['mobile'] === '01011112222'
                && $biz['network'] === 'DMT001'
                && [$biz['sendStartTime'], $biz['sendEndTime']] === ['2026-12-16 08:00:00', '2026-12-16 15:00:00']
                && str_starts_with($biz['remark'], BostaProvider::ALLOW_OPEN_NOTE.' / FRAGILE')
                && mb_strlen($biz['remark']) <= 200
                && mb_strlen($biz['items'][0]['itemName']) <= 30
                && mb_strlen($biz['items'][0]['desc']) <= 100;
        });
    }

    public function test_opening_not_allowed_leaves_the_note_out_and_without_a_resolved_place_the_typed_town_goes(): void
    {
        $this->configureOrders();
        Http::fake([self::API.'/order/addOrder' => Http::response(['code' => '1', 'msg' => 'success', 'data' => ['billCode' => 'UEG3']])]);

        app(CarrierManager::class)->carrier(Carrier::Jnt)->createShipment($this->request(allowOpen: false));

        Http::assertSent(function (Request $request) {
            $biz = json_decode($request['bizContent'], true);

            return $biz['remark'] === 'FRAGILE'
                && [$biz['receiver']['prov'], $biz['receiver']['city'], $biz['receiver']['area']] === ['Damietta', 'كفر سعد', 'كفر سعد']
                && ! isset($biz['network'], $biz['sendStartTime'], $biz['sendEndTime']);
        });
    }

    public function test_an_incomplete_sender_is_refused_before_anything_is_sent(): void
    {
        $this->configureOrders(['couriers-eg.sender' => [...self::SENDER, 'area' => '', 'city' => null]]);
        Http::fake();

        try {
            app(CarrierManager::class)->carrier(Carrier::Jnt)->createShipment($this->request());
            $this->fail('booked without a complete sender');
        } catch (CarrierException $e) {
            $this->assertStringContainsString('missing city, area', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_a_parcel_handed_over_by_someone_else_carries_that_sender_instead_of_the_settings_one(): void
    {
        $this->configureOrders();
        Http::fake([self::API.'/order/addOrder' => Http::response(['code' => '1', 'msg' => 'success', 'data' => ['billCode' => 'UEG3']])]);
        $other = ['name' => 'Second hub', 'phone' => '+20 122 222 2222', 'address' => '5 Port St', 'area' => 'Al Manakh', 'city' => 'Port Said', 'governorate' => 'Port Said'];

        app(CarrierManager::class)->carrier(Carrier::Jnt)->createShipment($this->request(sender: $other));

        Http::assertSent(fn (Request $request) => json_decode($request['bizContent'], true)['sender'] === [
            'name' => 'Second hub', 'mobile' => '01222222222', 'phone' => '01222222222', 'countryCode' => 'EGY',
            'prov' => 'Port Said', 'city' => 'Port Said', 'area' => 'Al Manakh', 'street' => '5 Port St',
        ]);
    }

    public function test_costs_read_the_reference_freight_per_waybill(): void
    {
        $this->configureOrders();
        Http::fake([self::API.'/waybill/getWaybillInfo' => Http::response(['code' => '1', 'msg' => 'success', 'data' => [
            ['waybillNo' => 'UEG1', 'isSign' => 1, 'packageChargeWeight' => 3.6, 'totalFreight' => 70.5, 'freight' => 60],
            ['waybillNo' => 'UEG2', 'isSign' => 0, 'freight' => 55],
            ['waybillNo' => 'UEG3', 'isSign' => 0],
        ]])]);

        $costs = app(CarrierManager::class)->carrier(Carrier::Jnt)->costs(['UEG1', 'UEG2', 'UEG3']);

        $this->assertSame(['UEG1' => 7050, 'UEG2' => 5500], array_map(fn ($money) => $money->minor, $costs));
        Http::assertSent(fn (Request $request) => json_decode($request['bizContent'], true)['waybillNos'] === ['UEG1', 'UEG2', 'UEG3']);
    }

    /** The trace as J&T Egypt sends it live (2026-12-20): newest first, each scan naming its branch and where it is. */
    public function test_the_trace_tells_the_whole_route_oldest_first_each_step_with_its_branchs_place(): void
    {
        Http::fake([self::API.'/logistics/trace' => Http::response(['code' => '1', 'msg' => 'success', 'data' => [['billCode' => 'JT1', 'details' => [
            ['scanTime' => '2026-12-20 08:59:58', 'scanTypeCode' => 92, 'scanNetworkName' => 'GI-Imbaba BR', 'scanNetworkProvince' => 'الجيزة', 'scanNetworkCity' => 'إمبابة'],
            ['scanTime' => '2026-12-19 10:39:56', 'scanTypeCode' => 110, 'scanNetworkName' => 'GI-Haram BR', 'probleDescription' => 'Abnormal parcelScan,310,Three-segment code error,'],
            ['scanTime' => '2026-12-17 18:51:11', 'scanTypeCode' => 10, 'scanNetworkProvince' => 'دمياط', 'scanNetworkCity' => 'دمياط'],
            ['scanTime' => '2026-12-17 16:00:00', 'scanTypeCode' => 1],
        ]]]])]);
        $jnt = app(CarrierManager::class)->carrier(Carrier::Jnt);

        $route = $jnt->history('JT1', null);

        $this->assertInstanceOf(TracksHistory::class, $jnt);
        $this->assertSame(['1', '10', '110', '92'], array_map(fn ($step) => $step->carrierStatus, $route));
        $this->assertSame([null, 'دمياط', 'GI-Haram BR', 'الجيزة'], array_map(fn ($step) => $step->location, $route));
        $this->assertSame('Abnormal parcelScan,310,Three-segment code error,', $route[2]->note);
        $latest = $jnt->track('JT1', null);
        $this->assertSame(['92', 'الجيزة'], [$latest->carrierStatus, $latest->location]);
    }

    public function test_a_push_carries_each_scans_place_too(): void
    {
        $push = HttpRequest::create('/webhook', 'POST', ['bizContent' => json_encode(['billCode' => 'JT1', 'details' => [
            ['scanTime' => '2026-12-20 03:27:25', 'scanTypeCode' => 50, 'scanNetworkName' => '10thRamadanCityHub', 'scanNetworkProvince' => 'الشرقية', 'scanNetworkCity' => 'مدينة العاشر من رمضان'],
            ['scanTime' => '2026-12-20 09:00:00', 'scanTypeCode' => 92, 'scanNetworkName' => 'MA-Mansoura DC', 'scanNetworkCity' => 'المنصورة'],
        ]])]);

        $updates = app(CarrierManager::class)->carrier(Carrier::Jnt)->parseWebhook($push);

        $this->assertSame([['50', 'الشرقية'], ['92', 'المنصورة']], array_map(fn ($update) => [$update->carrierStatus, $update->location], $updates));
    }

    public function test_a_parcel_without_scans_yet_is_created_with_an_empty_route(): void
    {
        Http::fake([self::API.'/logistics/trace' => Http::response(['code' => '1', 'msg' => 'success', 'data' => [['billCode' => 'JT1', 'details' => []]]])]);
        $jnt = app(CarrierManager::class)->carrier(Carrier::Jnt);

        $this->assertSame([], $jnt->history('JT1', null));
        $this->assertSame(TrackingStatus::Created, $jnt->track('JT1', null)->status);
    }

    /** @param  array<string, mixed>  $more */
    private function configureOrders(array $more = []): void
    {
        config([
            'couriers-eg.carriers.jnt.sandbox.customer_code' => 'J0086024138',
            'couriers-eg.carriers.jnt.sandbox.customer_password' => 'pw',
            'couriers-eg.carriers.jnt.sandbox.default_weight' => '1',
            'couriers-eg.sender' => self::SENDER,
            ...$more,
        ]);
    }

    /** @param  array<string, string>|null  $destination */
    private function request(bool $allowOpen = false, ?array $destination = null, ?CarbonImmutable $collectFrom = null, ?CarbonImmutable $collectUntil = null, ?array $sender = null): ShipmentRequest
    {
        return new ShipmentRequest(
            reference: 'ORD-2', receiverName: 'Mona', receiverPhone: '+20 101 111 2222', receiverSecondPhone: null, receiverEmail: null,
            addressLine: '10 Abbas El Akkad', building: null, floor: null, apartment: null, area: null, city: 'Damietta', governorate: 'damietta',
            latitude: null, longitude: null, description: 'Handmade ceramic vase with a gold rim, large', pieces: 1,
            cashOnDelivery: Money::of(10000), declaredValue: Money::of(10000), fragile: true, waybillNote: 'FRAGILE',
            locality: 'كفر سعد', allowOpen: $allowOpen, destination: $destination, collectFrom: $collectFrom, collectUntil: $collectUntil, sender: $sender,
        );
    }
}
