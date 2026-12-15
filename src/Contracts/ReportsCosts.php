<?php

namespace Deva7mad\LaravelCouriersEg\Contracts;

use Deva7mad\LaravelCouriersEg\Exceptions\CarrierException;
use Deva7mad\LaravelCouriersEg\Money;

/** A carrier that can say what it charges for parcels already booked (J&T getWaybillInfo). */
interface ReportsCosts
{
    /**
     * @param  list<string>  $trackingNumbers
     * @return array<string, Money> tracking number => cost; parcels it says nothing about are left out
     *
     * @throws CarrierException
     */
    public function costs(array $trackingNumbers): array;
}
