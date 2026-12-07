<?php

namespace Deva7mad\LaravelCouriersEg\Tests;

use Deva7mad\LaravelCouriersEg\Carriers\ConfigurableProvider;
use Deva7mad\LaravelCouriersEg\Data\Parcel;
use Deva7mad\LaravelCouriersEg\Data\ShipmentRequest;
use Deva7mad\LaravelCouriersEg\Enums\Governorate;
use Deva7mad\LaravelCouriersEg\Enums\ParcelSize;
use Deva7mad\LaravelCouriersEg\Enums\TrackingStatus;
use Deva7mad\LaravelCouriersEg\Events\TrackingUpdated;
use Deva7mad\LaravelCouriersEg\Exceptions\CarrierException;
use Deva7mad\LaravelCouriersEg\Facades\Couriers;
use Deva7mad\LaravelCouriersEg\Learning\StatusLearner;
use Deva7mad\LaravelCouriersEg\Money;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

/** A courier described in config alone: templates in, dot paths out, its own status words and webhook. */
class ConfigurableProviderTest extends TestCase
{
    private const API = 'https://sandbox.acme.test/api';

    protected function defineEnvironment($app): void
    {
        $app['config']->set('couriers-eg.webhooks.enabled', true);
        $app['config']->set('couriers-eg.carriers.acme', [
            'driver' => 'config',
            'mode' => 'production',
            'sandbox' => ['base_url' => self::API],
            'production' => ['base_url' => 'https://api.acme.test/api'],
            'auth' => ['type' => 'header', 'name' => 'X-Api-Key', 'value' => 'acme-key'],
            'endpoints' => [
                'create' => ['method' => 'POST', 'path' => 'orders', 'body' => [
                    'ref' => '{reference}', 'name' => '{receiverName}', 'address' => '{addressLine}, {city}',
                    'cod' => '{cashOnDelivery}', 'pickup' => ['phone' => '{sender.phone}'], 'floor' => '{floor}',
                ], 'tracking_number' => 'data.awb', 'external_id' => 'data.id'],
                'label' => ['method' => 'GET', 'path' => 'orders/{externalId}/label', 'type' => 'url', 'url' => 'data.url'],
                'track' => ['method' => 'GET', 'path' => 'track/{trackingNumber}', 'status' => 'data.status', 'note' => 'data.text', 'occurred_at' => 'data.at'],
            ],
            'statuses' => ['DELIVERED' => 'delivered', 'With Courier' => 'picked_up'],
            'webhook' => ['secret' => 'hook-secret', 'header' => 'X-Signature', 'scheme' => 'hmac_sha256', 'items' => 'events',
                'tracking_number' => 'awb', 'status' => 'state', 'event_id' => 'id'],
        ]);
        $app['config']->set('couriers-eg.sender.phone', '01099999999');
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_it_is_built_from_config_and_calls_its_sandbox_outside_production(): void
    {
        $this->assertInstanceOf(ConfigurableProvider::class, Couriers::carrier('acme'));
        $this->assertTrue(Couriers::supports('acme'));
        $this->assertContains('acme', Couriers::names());
    }

    public function test_a_booking_fills_the_templates_and_reads_the_answer(): void
    {
        Http::fake([self::API.'/orders' => Http::response(['data' => ['awb' => 'AC123', 'id' => 77]])]);

        $booked = Couriers::carrier('acme')->createShipment($this->request());

        $this->assertSame(['AC123', '77'], [$booked->trackingNumber, $booked->externalId]);
        Http::assertSent(fn (Request $r) => $r->hasHeader('X-Api-Key', 'acme-key')
            && $r['ref'] === 'ORD-1' && $r['address'] === '12 Nile St, Cairo' && $r['cod'] === 475.0
            && $r['pickup'] === ['phone' => '01099999999'] && ! array_key_exists('floor', $r->data()));
    }

    public function test_tracking_maps_its_words_case_insensitively_and_learns_unknown_ones(): void
    {
        Http::fake([
            self::API.'/track/AC1' => Http::response(['data' => ['status' => 'with courier', 'at' => '2026-12-07T10:00:00Z']]),
            self::API.'/track/AC2' => Http::response(['data' => ['status' => 'RTO_IN_PROGRESS', 'text' => 'Returning to shipper']]),
        ]);

        $known = Couriers::carrier('acme')->track('AC1', null);
        $unknown = Couriers::carrier('acme')->track('AC2', null);

        $this->assertSame([TrackingStatus::PickedUp, '2026-12-07'], [$known->status, $known->occurredAt->toDateString()]);
        $this->assertSame(TrackingStatus::Unknown, $unknown->status);
        $this->assertSame('returning', app(StatusLearner::class)->unknown('acme')[0]['suggestion']);
    }

    public function test_a_label_link_and_a_missing_operation(): void
    {
        Http::fake([self::API.'/orders/77/label' => Http::response(['data' => ['url' => 'https://acme.test/l/77.pdf']])]);

        $this->assertSame('https://acme.test/l/77.pdf', Couriers::carrier('acme')->getLabel('AC123', '77')->url);
        $this->expectExceptionObject(CarrierException::notImplemented('acme', 'cancel'));
        Couriers::carrier('acme')->cancel('AC123', '77');
    }

    public function test_a_refusal_carries_the_couriers_message(): void
    {
        Http::fake([self::API.'/orders' => Http::response(['message' => 'Invalid phone'], 422)]);

        $this->expectExceptionMessage('acme create: Invalid phone');
        Couriers::carrier('acme')->createShipment($this->request());
    }

    public function test_its_signed_webhook_reaches_the_app_and_a_bad_signature_is_refused(): void
    {
        Event::fake([TrackingUpdated::class]);
        $body = json_encode(['events' => [['id' => 'e1', 'awb' => 'AC123', 'state' => 'DELIVERED'], ['id' => 'e2', 'awb' => 'AC124', 'state' => 'With Courier']]]);
        $send = fn (string $signature) => $this->call('POST', '/webhooks/couriers/acme', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SIGNATURE' => $signature], $body);

        $send(hash_hmac('sha256', $body, 'hook-secret'))->assertOk();
        $send('forged')->assertUnauthorized();

        Event::assertDispatchedTimes(TrackingUpdated::class, 2);
        Event::assertDispatched(TrackingUpdated::class, fn (TrackingUpdated $e) => $e->update->eventKey === 'e1' && $e->update->status === TrackingStatus::Delivered);
    }

    public function test_a_zone_rate_card_prices_any_carrier(): void
    {
        config(['couriers-eg.rate_cards.acme' => [
            'type' => 'zone',
            'rates' => ['1' => 60, '2' => 80],
            'fees' => ['free_kg' => 1, 'extra_kg_fee' => 5, 'cod_fixed' => 5, 'cod_free_up_to' => 1000, 'cod_percent' => 1, 'vat_percent' => 14],
            'zones' => ['cairo' => '1', 'damietta' => '2', 'north_sinai' => ''],
            'city_zones' => [['zone' => '2', 'names' => ['Obour', 'العبور']]],
        ]]);
        $parcel = fn (Governorate $g, array $towns = []) => new Parcel($g, $towns, 2500, true, ParcelSize::Medium, true, Money::of(0), Money::of(150000), false);

        // zone 1: 60; 2.5 kg = 3 kg, 2 above the free one: 10; COD 5 + 1% of the 500 above 1,000 = 10; VAT 14% of 80
        $cairo = Couriers::carrier('acme')->quote($parcel(Governorate::Cairo))[0];
        $obour = Couriers::carrier('acme')->quote($parcel(Governorate::Qalyubia, ['العبور']))[0];
        $sinai = Couriers::carrier('acme')->quote($parcel(Governorate::NorthSinai))[0];

        $this->assertSame(['shipping' => 6000, 'weight' => 1000, 'cod' => 1000, 'vat' => 1120], $cairo->lines);
        $this->assertSame(['2', 'not_served'], [$obour->zone, $sinai->reason]);
    }

    private function request(): ShipmentRequest
    {
        return new ShipmentRequest('ORD-1', 'Layla', '01000000000', null, null, '12 Nile St', null, null, null, null, 'Cairo', 'cairo',
            null, null, 'Vase', 1, Money::of(47500), Money::of(40000));
    }
}
