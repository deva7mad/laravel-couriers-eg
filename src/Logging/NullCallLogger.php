<?php

namespace Deva7mad\LaravelCouriersEg\Logging;

use Deva7mad\LaravelCouriersEg\Contracts\CallLogger;

final class NullCallLogger implements CallLogger
{
    public function log(CarrierCall $call): void {}
}
