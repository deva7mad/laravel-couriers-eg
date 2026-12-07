<?php

namespace Deva7mad\LaravelCouriersEg\Logging;

use Deva7mad\LaravelCouriersEg\Contracts\CallLogger;
use Illuminate\Log\LogManager;

/** Writes each call to a Laravel log channel: a warning when the carrier failed, else an info line. */
final class LogChannelCallLogger implements CallLogger
{
    public function __construct(private readonly LogManager $logs, private readonly string $channel) {}

    public function log(CarrierCall $call): void
    {
        $this->logs->channel($this->channel)->log($call->failed() ? 'warning' : 'info', "{$call->carrier} {$call->operation}", $call->toArray());
    }
}
