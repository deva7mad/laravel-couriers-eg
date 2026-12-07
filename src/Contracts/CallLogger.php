<?php

namespace Deva7mad\LaravelCouriersEg\Contracts;

use Deva7mad\LaravelCouriersEg\Logging\CarrierCall;

/**
 * Where every carrier call is recorded. The package ships a null logger and a log-channel logger
 * (`couriers-eg.log_channel`); bind your own to keep calls in a table next to your shipments.
 */
interface CallLogger
{
    public function log(CarrierCall $call): void;
}
