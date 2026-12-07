<?php

namespace Deva7mad\LaravelCouriersEg\Contracts;

/**
 * Where a carrier's credentials and options come from. The default reads config/couriers-eg.php; bind
 * your own to keep them in the database (edited from an admin page, encrypted, …).
 */
interface CarrierSettings
{
    /**
     * Everything the adapter reads: the carrier's shared keys, the keys of the environment in use,
     * `sender` (where the courier collects) and `rate_card` (null when not priced from a contract).
     *
     * @return array<string, mixed>
     */
    public function for(string $carrier): array;

    /** 'sandbox' or 'production': where calls really go. */
    public function environment(string $carrier): string;

    /** Booked by hand (no API access): the manager builds ManualProvider, which still quotes from the rate card. */
    public function booksByHand(string $carrier): bool;
}
