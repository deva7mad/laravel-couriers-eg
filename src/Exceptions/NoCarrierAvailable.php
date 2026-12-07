<?php

namespace Deva7mad\LaravelCouriersEg\Exceptions;

use Deva7mad\LaravelCouriersEg\Routing\Candidate;

/**
 * CourierRouter found nobody to take the parcel: every candidate was ruled out or failed. A
 * CarrierException, transient when at least one carrier only failed transiently (worth retrying later).
 */
class NoCarrierAvailable extends CarrierException
{
    /**
     * @param  list<Candidate>  $candidates
     * @param  array<string, CarrierException>  $failures
     */
    public function __construct(public readonly array $candidates, public readonly array $failures = [])
    {
        $reasons = array_map(fn (Candidate $c) => $c->key().': '.($c->skipped ?? (isset($failures[$c->key()]) ? $failures[$c->key()]->getMessage() : 'not tried')), $candidates);
        $transient = array_filter($failures, fn (CarrierException $e) => $e->transient) !== [];

        parent::__construct('No carrier could take the parcel. '.implode('; ', $reasons), $transient, 'no_carrier_available');
    }
}
