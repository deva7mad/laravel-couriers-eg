<?php

namespace Deva7mad\LaravelCouriersEg\Tests;

use Deva7mad\LaravelCouriersEg\CarrierManager;
use Deva7mad\LaravelCouriersEg\Data\ShipmentRequest;
use Deva7mad\LaravelCouriersEg\Enums\Carrier;
use Deva7mad\LaravelCouriersEg\Money;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * J&T's sandbox counts a call toward joint debugging only with the account's `?uuid=` from its Sandbox
 * Mgt page; calls carry it when JNT_SANDBOX_UUID is set and stay plain without it.
 */
class JntProviderTest extends TestCase
{
    private const API = 'https://demoopenapi.jtjms-eg.com/webopenplatformapi/api';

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
        config([
            'couriers-eg.carriers.jnt.sandbox.customer_code' => 'J0086024138',
            'couriers-eg.carriers.jnt.sandbox.customer_password' => 'pw',
            'couriers-eg.carriers.jnt.sandbox.default_weight' => '1',
        ]);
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
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/order/printOrder') && json_decode($request['bizContent'], true)['printSize'] === '1');
    }
}
