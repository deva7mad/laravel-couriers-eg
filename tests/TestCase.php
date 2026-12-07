<?php

namespace Deva7mad\LaravelCouriersEg\Tests;

use Deva7mad\LaravelCouriersEg\CouriersEgServiceProvider;
use Deva7mad\LaravelCouriersEg\Facades\Couriers;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [CouriersEgServiceProvider::class];
    }

    protected function getPackageAliases($app): array
    {
        return ['Couriers' => Couriers::class];
    }

    /** @return array<string, mixed> the rate cards the pricing tests run against */
    protected static function rateCards(): array
    {
        return require __DIR__.'/Fixtures/rate_cards.php';
    }
}
