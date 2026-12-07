<?php

namespace Deva7mad\LaravelCouriersEg\Events;

use Deva7mad\LaravelCouriersEg\Data\TrackingUpdate;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A carrier pushed a status to the webhook route, and its signature / secret checked out. One event per
 * update the call carried. Carriers retry pushes: use `$update->eventKey` to apply each one once.
 */
class TrackingUpdated
{
    use Dispatchable;

    /** @param  array<mixed>  $payload  the webhook body, scrubbed by Redactor */
    public function __construct(
        public readonly string $carrier,
        public readonly TrackingUpdate $update,
        public readonly array $payload = [],
    ) {}
}
