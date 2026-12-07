<?php

namespace Deva7mad\LaravelCouriersEg\Routing;

/** How CourierRouter ranks the carriers that can take a parcel. */
enum Strategy: string
{
    /** Lowest total first; carriers without a price (no rate card) after every priced one, in the order given. */
    case Cheapest = 'cheapest';

    /** The order given (your preference), skipping carriers whose rate card says they can't take it. */
    case Priority = 'priority';
}
