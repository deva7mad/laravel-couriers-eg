<?php

namespace Deva7mad\LaravelCouriersEg\Tests;

use Deva7mad\LaravelCouriersEg\Enums\TrackingStatus;
use Deva7mad\LaravelCouriersEg\Events\TrackingUpdated;
use Illuminate\Support\Facades\Event;

/** The opt-in webhook route: the carrier's secret checked first, then one TrackingUpdated per update. */
class WebhookTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('couriers-eg.webhooks.enabled', true);
        $app['config']->set('couriers-eg.carriers.bosta.webhook_secret', 'bosta-secret');
    }

    public function test_a_verified_push_fires_tracking_updated_with_the_mapped_status(): void
    {
        Event::fake([TrackingUpdated::class]);

        $this->postJson('/webhooks/couriers/bosta', ['_id' => 'd1', 'trackingNumber' => '7234', 'state' => 45, 'timeStamp' => 1765000000000], ['Authorization' => 'bosta-secret'])
            ->assertOk();

        Event::assertDispatched(TrackingUpdated::class, fn (TrackingUpdated $e) => $e->carrier === 'bosta'
            && $e->update->trackingNumber === '7234'
            && $e->update->status === TrackingStatus::Delivered
            && $e->update->eventKey === 'd1:45:1765000000000');
    }

    public function test_a_wrong_secret_is_refused_before_anything_is_parsed(): void
    {
        Event::fake([TrackingUpdated::class]);

        $this->postJson('/webhooks/couriers/bosta', ['trackingNumber' => '7234', 'state' => 45], ['Authorization' => 'guess'])
            ->assertUnauthorized();

        Event::assertNotDispatched(TrackingUpdated::class);
    }

    public function test_an_unknown_carrier_is_not_found(): void
    {
        $this->postJson('/webhooks/couriers/nope', [])->assertNotFound();
    }
}
