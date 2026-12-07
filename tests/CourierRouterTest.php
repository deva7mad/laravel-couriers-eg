<?php

namespace Deva7mad\LaravelCouriersEg\Tests;

use Deva7mad\LaravelCouriersEg\Data\Parcel;
use Deva7mad\LaravelCouriersEg\Data\Quote;
use Deva7mad\LaravelCouriersEg\Data\ShipmentRequest;
use Deva7mad\LaravelCouriersEg\Enums\Governorate;
use Deva7mad\LaravelCouriersEg\Enums\ParcelSize;
use Deva7mad\LaravelCouriersEg\Exceptions\CarrierException;
use Deva7mad\LaravelCouriersEg\Exceptions\NoCarrierAvailable;
use Deva7mad\LaravelCouriersEg\Facades\Couriers;
use Deva7mad\LaravelCouriersEg\Money;
use Deva7mad\LaravelCouriersEg\Routing\Candidate;
use Deva7mad\LaravelCouriersEg\Routing\Strategy;
use Deva7mad\LaravelCouriersEg\Tests\Fakes\FakeCarrier;

/** Picking the carrier: rule out who can't take it, rank the rest, fall back on failure, rest a carrier that was down. */
class CourierRouterTest extends TestCase
{
    /** @var array<string, FakeCarrier> */
    private array $fakes = [];

    public function test_the_cheapest_priced_carrier_wins_and_unpriced_ones_come_after(): void
    {
        $this->fake('alpha', [FakeCarrier::priced('alpha', 9000)]);
        $this->fake('beta', [FakeCarrier::priced('beta', 7000)]);
        $this->fake('gamma', CarrierException::notImplemented('gamma', 'quote'));

        $keys = array_map(fn (Candidate $c) => $c->key(), Couriers::router(['gamma', 'alpha', 'beta'])->candidates($this->parcel()));

        $this->assertSame(['beta', 'alpha', 'gamma'], $keys);
    }

    public function test_a_carrier_that_does_not_serve_the_parcel_is_ruled_out_with_its_reason(): void
    {
        $this->fake('alpha', [Quote::unavailable('alpha', 'not_served')]);
        $this->fake('beta', [FakeCarrier::priced('beta', 7000)]);

        $candidates = Couriers::router(['alpha', 'beta'])->candidates($this->parcel());

        $this->assertSame(['beta', 'not_served'], [$candidates[0]->carrier, $candidates[1]->skipped]);
    }

    public function test_priority_keeps_your_order(): void
    {
        $this->fake('alpha', [FakeCarrier::priced('alpha', 9000)]);
        $this->fake('beta', [FakeCarrier::priced('beta', 7000)]);

        $this->assertSame('alpha', Couriers::router(['alpha', 'beta'])->strategy(Strategy::Priority)->choose($this->parcel())->carrier);
    }

    public function test_your_own_score_and_filter_decide(): void
    {
        $this->fake('alpha', [FakeCarrier::priced('alpha', 9000)]);
        $this->fake('beta', [FakeCarrier::priced('beta', 7000)]);
        $this->fake('gamma', [FakeCarrier::priced('gamma', 5000)]);

        $router = Couriers::router(['alpha', 'beta', 'gamma'])
            ->only(fn (Candidate $c) => $c->carrier !== 'gamma')
            ->strategy(fn (Candidate $c) => $c->carrier === 'alpha' ? 1 : 2);

        $this->assertSame('alpha', $router->choose($this->parcel())->carrier);
        $this->assertSame('rejected', collect($router->candidates($this->parcel()))->firstWhere('carrier', 'gamma')->skipped);
    }

    public function test_an_aggregator_competes_per_courier_and_books_with_the_chosen_one(): void
    {
        $this->fake('alpha', [FakeCarrier::priced('alpha', 9000)]);
        $this->fake('agg', [FakeCarrier::priced('agg', 9500, 'pdc'), FakeCarrier::priced('agg', 8000, 'jnt')]);

        $booking = Couriers::router(['alpha', 'agg'])->book($this->parcel(), $this->request());

        $this->assertSame(['agg', 'jnt'], [$booking->carrier(), $booking->courier()]);
        $this->assertSame('jnt', $this->fakes['agg']->booked[0]->courier);
    }

    public function test_a_failed_booking_falls_back_to_the_next_and_a_carrier_that_was_down_sits_out(): void
    {
        $this->fake('alpha', [FakeCarrier::priced('alpha', 7000)], CarrierException::down('alpha create: HTTP 503'));
        $this->fake('beta', [FakeCarrier::priced('beta', 9000)]);

        $booking = Couriers::router(['alpha', 'beta'])->book($this->parcel(), $this->request());
        $next = Couriers::router(['alpha', 'beta'])->candidates($this->parcel());

        $this->assertSame('beta', $booking->carrier());
        $this->assertSame(['alpha'], array_keys($booking->failures));
        $this->assertSame(['beta', 'cooling_down'], [$next[0]->carrier, $next[1]->skipped]);
    }

    public function test_when_every_usable_carrier_is_cooling_down_they_are_tried_anyway(): void
    {
        $this->fake('alpha', [FakeCarrier::priced('alpha', 7000)]);
        cache()->put('couriers-eg:cooldown:alpha', true, 60);

        $this->assertSame('ALPHA-1', Couriers::router(['alpha'])->book($this->parcel(), $this->request())->booked->trackingNumber);
    }

    public function test_nobody_able_to_take_it_says_why_and_is_transient_when_an_outage_was_involved(): void
    {
        $this->fake('alpha', [Quote::unavailable('alpha', 'over_weight')]);
        $this->fake('beta', [FakeCarrier::priced('beta', 9000)], CarrierException::down('beta create: timeout'));

        try {
            Couriers::router(['alpha', 'beta'])->book($this->parcel(), $this->request());
            $this->fail('Expected NoCarrierAvailable');
        } catch (NoCarrierAvailable $e) {
            $this->assertTrue($e->transient);
            $this->assertStringContainsString('alpha: over_weight', $e->getMessage());
            $this->assertStringContainsString('beta: beta create: timeout', $e->getMessage());
        }
    }

    public function test_without_named_carriers_it_routes_between_those_with_a_rate_card(): void
    {
        config(['couriers-eg.rate_cards' => ['beta' => ['type' => 'zone']]]);
        $this->fake('beta', [FakeCarrier::priced('beta', 9000)]);

        $this->assertSame('beta', Couriers::router()->choose($this->parcel())->carrier);
    }

    /** @param  list<Quote>|CarrierException  $quotes */
    private function fake(string $name, array|CarrierException $quotes, ?CarrierException $bookingFails = null): void
    {
        $this->fakes[$name] = new FakeCarrier($name, $quotes, $bookingFails);
        Couriers::extend($name, fn () => $this->fakes[$name]);
    }

    private function parcel(): Parcel
    {
        return new Parcel(Governorate::Cairo, [], 1000, true, ParcelSize::Medium, true, Money::of(0), Money::of(0), false);
    }

    private function request(): ShipmentRequest
    {
        return new ShipmentRequest('ORD-1', 'Layla', '01000000000', null, null, '12 Nile St', null, null, null, null, 'Cairo', 'cairo',
            null, null, 'Vase', 1, Money::of(0), Money::of(0));
    }
}
