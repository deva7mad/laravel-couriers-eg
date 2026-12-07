<?php

namespace Deva7mad\LaravelCouriersEg\Tests;

/** The webhook route exists only when an app turns it on. */
class WebhookRouteDisabledTest extends TestCase
{
    public function test_no_route_is_registered_by_default(): void
    {
        $this->postJson('/webhooks/couriers/bosta', [])->assertNotFound();
    }
}
