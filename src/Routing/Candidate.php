<?php

namespace Deva7mad\LaravelCouriersEg\Routing;

use Deva7mad\LaravelCouriersEg\Data\Quote;

/**
 * One way to ship the parcel: a carrier (and, behind an aggregator, a courier), with its quote when
 * its rate card priced it. `skipped` says why it was ruled out: a quote reason (not_served,
 * over_weight…), `cooling_down` after a recent outage, or `rejected` by your filter.
 */
final readonly class Candidate
{
    public function __construct(
        public string $carrier,
        public ?string $courier,
        public ?Quote $quote,
        public ?string $skipped = null,
    ) {}

    public function isPriced(): bool
    {
        return $this->quote?->available === true;
    }

    /** Carrier and courier as one key ("bosta", "sideup:pdc"). */
    public function key(): string
    {
        return $this->carrier.($this->courier ? ":{$this->courier}" : '');
    }
}
