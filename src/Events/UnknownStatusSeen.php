<?php

namespace Deva7mad\LaravelCouriersEg\Events;

use Deva7mad\LaravelCouriersEg\Enums\TrackingStatus;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A carrier sent a status code no table maps, for the first time. Tell someone: `suggestion` is our
 * reading of the carrier's words, to confirm in `couriers-eg.status_overrides`.
 */
class UnknownStatusSeen
{
    use Dispatchable;

    public function __construct(
        public readonly string $carrier,
        public readonly string $code,
        public readonly ?string $note,
        public readonly ?TrackingStatus $suggestion,
    ) {}
}
