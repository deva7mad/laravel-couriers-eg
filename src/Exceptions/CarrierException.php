<?php

namespace Deva7mad\LaravelCouriersEg\Exceptions;

use RuntimeException;

/**
 * A carrier call that didn't work. `transient` says whether trying again could help (the carrier is
 * down, timed out, rate-limited us) or not (it refused the request: bad address, bad credentials,
 * a missing adapter TODO). Retry only the transient ones (a queued job's retries are a good fit).
 *
 * The message is for logs and an admin, never the end customer; it is the carrier's own
 * words or a code, and never carries credentials or the receiver's details.
 */
class CarrierException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly bool $transient,
        /** translation key under couriers-eg::couriers.errors */
        public readonly string $errorCode = 'carrier_error',
    ) {
        parent::__construct($message);
    }

    public static function down(string $message): self
    {
        return new self($message, true, 'carrier_unavailable');
    }

    public static function refused(string $message): self
    {
        return new self($message, false, 'carrier_refused');
    }

    /** The adapter can't do this yet: the carrier's docs weren't available when it was written. */
    public static function notImplemented(string $carrier, string $what): self
    {
        return new self("{$carrier}: {$what} is not implemented (see the adapter's TODO)", false, 'carrier_not_implemented');
    }

    public static function notConfigured(string $carrier): self
    {
        return new self("{$carrier}: credentials are not configured for this environment", false, 'carrier_not_configured');
    }

    /** The failure in the app's language, for an admin (couriers-eg::couriers.errors). */
    public function label(): string
    {
        return __("couriers-eg::couriers.errors.{$this->errorCode}");
    }
}
