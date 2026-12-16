<?php

namespace Deva7mad\LaravelCouriersEg\Tests;

use Carbon\CarbonImmutable;
use Deva7mad\LaravelCouriersEg\Data\PickupLocation;
use Deva7mad\LaravelCouriersEg\Data\PickupRequest;
use Deva7mad\LaravelCouriersEg\Facades\Couriers;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** Bosta's courier comes to one business location: a visit to another doesn't collect from it. */
class BostaPickupTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['couriers-eg.carriers.bosta.sandbox.api_key' => 'k', 'couriers-eg.carriers.bosta.sandbox.business_location_id' => 'LOC-MAIN']);
        Http::preventStrayRequests();
    }

    public function test_a_days_visit_is_found_for_its_own_location_only(): void
    {
        Http::fake(['stg-app.bosta.co/*' => Http::response(['success' => true, 'data' => ['list' => [
            ['_id' => 'P-SECOND', 'state' => 'Requested', 'scheduledDate' => '2026-12-17T00:00:00.000Z', 'businessLocationId' => 'LOC-SECOND'],
            ['_id' => 'P-MAIN', 'state' => 'Requested', 'scheduledDate' => '2026-12-17T00:00:00.000Z', 'businessLocationId' => 'LOC-MAIN'],
        ]]])]);
        $day = CarbonImmutable::parse('2026-12-17');

        $this->assertSame('P-MAIN', Couriers::carrier('bosta')->findPickup($day)?->id);
        $this->assertSame('P-SECOND', Couriers::carrier('bosta')->findPickup($day, 'LOC-SECOND')?->id);
        $this->assertNull(Couriers::carrier('bosta')->findPickup($day, 'LOC-THIRD'));
    }

    public function test_the_business_locations_are_listed_by_name_with_the_default_marked(): void
    {
        Http::fake(['stg-app.bosta.co/*' => Http::response(['success' => true, 'data' => ['list' => [
            ['_id' => 'LOC-MAIN', 'locationName' => 'العمل', 'isDefault' => true], ['_id' => 'LOC-SECOND', 'locationName' => 'Port Said'],
        ]]])]);

        $this->assertEquals([new PickupLocation('LOC-MAIN', 'العمل', true), new PickupLocation('LOC-SECOND', 'Port Said')], Couriers::carrier('bosta')->pickupLocations());
    }

    public function test_a_location_added_in_bosta_since_the_last_list_is_there(): void
    {
        Http::fakeSequence('stg-app.bosta.co/*')
            ->push(['success' => true, 'data' => ['list' => [['_id' => 'LOC-MAIN', 'locationName' => 'Main', 'isDefault' => true]]]])
            ->push(['success' => true, 'data' => ['list' => [['_id' => 'LOC-MAIN', 'locationName' => 'Main', 'isDefault' => true], ['_id' => 'LOC-NEW', 'locationName' => 'New']]]]);

        Couriers::carrier('bosta')->pickupLocations();

        $this->assertSame(['LOC-MAIN', 'LOC-NEW'], array_column(Couriers::carrier('bosta')->pickupLocations(), 'id'));
    }

    public function test_a_visit_is_requested_to_the_named_location_with_its_contact(): void
    {
        Http::fake(['stg-app.bosta.co/*' => Http::response(['success' => true, 'data' => ['_id' => 'P-1', 'state' => 'Requested', 'scheduledDate' => '2026-12-17T00:00:00.000Z']])]);

        Couriers::carrier('bosta')->requestPickup(new PickupRequest(date: CarbonImmutable::parse('2026-12-17'), contactName: 'Second hub', contactPhone: '+201222222222', parcels: 1, trackingNumbers: [], note: '', locationId: 'LOC-SECOND'));

        Http::assertSent(fn (Request $r) => $r['businessLocationId'] === 'LOC-SECOND' && $r['contactPerson'] === ['name' => 'Second hub', 'phone' => '+201222222222']);
    }
}
