<?php

namespace Deva7mad\LaravelCouriersEg\Tests;

use Deva7mad\LaravelCouriersEg\Contracts\TracksHistory;
use Deva7mad\LaravelCouriersEg\Enums\TrackingStatus;
use Deva7mad\LaravelCouriersEg\Facades\Couriers;
use Illuminate\Support\Facades\Http;

/**
 * Bosta's route of a parcel, read from GET /deliveries/business/{trackingNumber}: the `log` entries that move
 * `state_code` (shaped as in a live answer, 2026-12-09), the hub where one was received, the current state
 * closing the list, and `timeline` when there is no log.
 */
class BostaHistoryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['couriers-eg.carriers.bosta.sandbox.api_key' => 'k']);
        Http::preventStrayRequests();
    }

    public function test_the_route_is_every_state_change_in_the_log_with_the_hub_that_received_the_parcel(): void
    {
        Http::fake(['stg-app.bosta.co/*' => Http::response(['success' => true, 'data' => [
            'state' => ['value' => 'Received at warehouse', 'code' => 24, 'receivedAtWarehouse' => ['time' => '2026-12-09T10:26:39.543Z', 'warehouse' => ['name' => 'Domiatta Hub', 'nameAr' => 'مخزن دمياط']]],
            'log' => [
                ['actionType' => 'CREATE', 'time' => '2026-12-06T18:24:02.763Z', 'actionsList' => ['state_code' => ['before' => null, 'after' => 10], 'state_value' => ['before' => null, 'after' => 'Pickup requested']]],
                ['actionType' => 'UPDATE', 'time' => '2026-12-06T18:24:03.176Z', 'actionsList' => ['assignedHub__id' => ['before' => null, 'after' => '030000000075']]],
                ['actionType' => 'AWB_PRINTING_LOG', 'time' => '2026-12-06T18:24:06.413Z', 'actionsList' => null],
                ['actionType' => 'UPDATE', 'time' => '2026-12-08T12:47:17.763Z', 'actionsList' => ['state_code' => ['before' => 10, 'after' => 21]]],
                ['actionType' => 'UPDATE', 'time' => '2026-12-09T10:26:39.544Z', 'actionsList' => [
                    'state_code' => ['before' => 21, 'after' => 24],
                    'state_receivedAtWarehouse_warehouse' => ['before' => null, 'after' => ['_id' => 'P92', 'name' => 'Domiatta Hub', 'nameAr' => 'مخزن دمياط', 'type' => 'LAST_MILE_HUB']],
                ]],
            ],
            'timeline' => [['value' => 'new', 'code' => 10, 'done' => true, 'date' => '2026-12-06T18:24:02.813Z']],
        ]])]);

        $bosta = Couriers::carrier('bosta');
        $this->assertInstanceOf(TracksHistory::class, $bosta);
        $route = $bosta->history('1774148507', null);

        $this->assertSame(['10', '21', '24'], array_map(fn ($step) => $step->carrierStatus, $route));
        $this->assertSame([TrackingStatus::Created, TrackingStatus::PickedUp, TrackingStatus::InTransit], array_map(fn ($step) => $step->status, $route));
        $this->assertSame([null, null, 'Domiatta Hub'], array_map(fn ($step) => $step->location, $route));
        $this->assertSame('2026-12-08T12:47:17+00:00', $route[1]->occurredAt?->toIso8601String());
    }

    public function test_without_a_log_the_done_steps_of_the_timeline_are_the_route_and_the_current_state_closes_it(): void
    {
        Http::fake(['stg-app.bosta.co/*' => Http::response(['data' => [
            'state' => ['code' => 41],
            'timeline' => [
                ['value' => 'new', 'code' => 10, 'done' => true, 'date' => '2026-12-06T18:24:02.813Z'],
                ['value' => 'picked_up', 'code' => 21, 'done' => true, 'date' => '2026-12-08T12:47:17.730Z'],
                ['value' => 'delivered', 'code' => 45, 'done' => false],
            ],
        ]])]);

        $route = Couriers::carrier('bosta')->history('1774148507', null);

        $this->assertSame(['10', '21', '41'], array_map(fn ($step) => $step->carrierStatus, $route));
        $this->assertSame(TrackingStatus::OutForDelivery, $route[2]->status);
        $this->assertNull($route[2]->occurredAt);
    }
}
