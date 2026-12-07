<?php

namespace Deva7mad\LaravelCouriersEg\Tests;

use Deva7mad\LaravelCouriersEg\CarrierHttp;
use Deva7mad\LaravelCouriersEg\Carriers\BostaProvider;
use Deva7mad\LaravelCouriersEg\Carriers\JntProvider;
use Deva7mad\LaravelCouriersEg\Carriers\ManualProvider;
use Deva7mad\LaravelCouriersEg\Carriers\TurboProvider;
use Deva7mad\LaravelCouriersEg\Contracts\CallLogger;
use Deva7mad\LaravelCouriersEg\Contracts\ShippingProvider;
use Deva7mad\LaravelCouriersEg\Enums\Carrier;
use Deva7mad\LaravelCouriersEg\Exceptions\CarrierException;
use Deva7mad\LaravelCouriersEg\Facades\Couriers;
use Deva7mad\LaravelCouriersEg\Logging\CarrierCall;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

/**
 * Building adapters: the sandbox outside production, by-hand carriers, carriers you register, and every
 * call logged (scrubbed, tied to your reference) with outages told apart from refusals.
 */
class CarrierManagerTest extends TestCase
{
    public function test_outside_production_a_carrier_in_production_mode_still_calls_its_sandbox(): void
    {
        config(['couriers-eg.carriers.bosta.mode' => 'production']);

        $this->assertSame('sandbox', Couriers::environment(Carrier::Bosta));
    }

    public function test_in_production_the_mode_decides(): void
    {
        $this->app['env'] = 'production';
        config(['couriers-eg.carriers.bosta.mode' => 'production', 'couriers-eg.carriers.jnt.mode' => 'sandbox']);

        $this->assertSame(['production', 'sandbox'], [Couriers::environment('bosta'), Couriers::environment('jnt')]);
    }

    public function test_the_adapter_reads_the_keys_of_the_environment_in_use(): void
    {
        config([
            'couriers-eg.carriers.bosta.sandbox.api_key' => 'sandbox-key',
            'couriers-eg.carriers.bosta.production.api_key' => 'live-key',
        ]);
        Http::fake(['*' => Http::response(['data' => ['state' => ['code' => 24]]])]);

        Couriers::carrier('bosta')->track('T1', null);

        Http::assertSent(fn ($request) => $request->header('Authorization') === ['sandbox-key'] && str_starts_with($request->url(), 'https://stg-app.bosta.co'));
    }

    public function test_a_carrier_booked_by_hand_gets_the_manual_adapter_which_refuses_api_calls(): void
    {
        config(['couriers-eg.carriers.jnt.by_hand' => true]);
        $jnt = Couriers::carrier(Carrier::Jnt);

        $this->assertInstanceOf(ManualProvider::class, $jnt);
        $this->expectExceptionObject(new CarrierException('jnt: track is done by hand (no API access)', false, 'carrier_by_hand'));
        $jnt->track('T1', null);
    }

    public function test_built_in_carriers_get_their_own_adapter(): void
    {
        $this->assertInstanceOf(BostaProvider::class, Couriers::carrier('bosta'));
        $this->assertInstanceOf(JntProvider::class, Couriers::carrier(Carrier::Jnt));
    }

    public function test_a_registered_carrier_is_built_with_its_settings(): void
    {
        config(['couriers-eg.carriers.acme.api_key' => 'acme-key']);
        $received = null;
        Couriers::extend('acme', function (array $settings, CarrierHttp $http, string $name) use (&$received) {
            $received = [$settings['api_key'], $name];

            return new TurboProvider(Carrier::Turbo, $settings, $http);
        });

        $this->assertInstanceOf(ShippingProvider::class, Couriers::carrier('acme'));
        $this->assertSame(['acme-key', 'acme'], $received);
        $this->assertTrue(Couriers::supports('acme'));
        $this->assertContains('acme', Couriers::names());
    }

    public function test_an_unknown_carrier_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Couriers::carrier('nope');
    }

    public function test_every_call_is_logged_scrubbed_and_tied_to_the_reference(): void
    {
        $calls = $this->recordCalls();
        config(['couriers-eg.carriers.bosta.sandbox.api_key' => 'secret-key']);
        Http::fake(['*' => Http::response(['data' => ['state' => ['code' => 45]], 'receiver' => ['phone' => '01000000000']])]);

        Couriers::withReference(42, fn () => Couriers::carrier('bosta')->track('T1', null));
        Couriers::carrier('bosta')->track('T2', null);

        $this->assertCount(2, $calls);
        [$first, $second] = $calls;
        $this->assertSame(['bosta', 'track', 'GET', 200, 42], [$first->carrier, $first->operation, $first->method, $first->statusCode, $first->reference]);
        $this->assertSame('[redacted]', $first->response['receiver']);
        $this->assertNull($second->reference);
    }

    public function test_a_carrier_answering_5xx_is_a_transient_failure_and_a_4xx_is_not(): void
    {
        $calls = $this->recordCalls();
        config(['couriers-eg.carriers.bosta.sandbox.api_key' => 'k']);
        Http::fake([
            '*/T1' => Http::response('down', 503),
            '*/T2' => Http::response(['message' => 'Delivery not found'], 404),
        ]);

        $outage = $this->failure(fn () => Couriers::carrier('bosta')->track('T1', null));
        $refusal = $this->failure(fn () => Couriers::carrier('bosta')->track('T2', null));

        $this->assertSame([true, 'carrier_unavailable'], [$outage->transient, $outage->errorCode]);
        $this->assertSame([false, 'carrier_refused'], [$refusal->transient, $refusal->errorCode]);
        $this->assertTrue($calls[0]->failed());
    }

    public function test_a_soap_client_fault_is_a_refusal_not_an_outage(): void
    {
        Http::fake(['*' => Http::response('<soap:Envelope><soap:Body><soap:Fault><faultcode>soap:Client</faultcode><faultstring>Invalid ClientID</faultstring></soap:Fault></soap:Body></soap:Envelope>', 500)]);

        $fault = $this->failure(fn () => app(CarrierHttp::class)->send('naqel', 'create', 'POST', 'https://naqel.test/x.asmx', fn ($r) => $r));

        $this->assertSame([false, 'naqel create: Invalid ClientID'], [$fault->transient, $fault->getMessage()]);
    }

    public function test_a_failure_reads_in_the_apps_language(): void
    {
        $this->app->setLocale('ar');

        $this->assertSame('رفضت شركة الشحن الحجز.', CarrierException::refused('x')->label());
        $this->assertSame('بوسطة', Carrier::Bosta->label());
    }

    /** @return \ArrayObject<int, CarrierCall> */
    private function recordCalls(): \ArrayObject
    {
        $calls = new \ArrayObject;
        $this->app->instance(CallLogger::class, new class($calls) implements CallLogger
        {
            public function __construct(private \ArrayObject $calls) {}

            public function log(CarrierCall $call): void
            {
                $this->calls->append($call);
            }
        });

        return $calls;
    }

    private function failure(callable $call): CarrierException
    {
        try {
            $call();
        } catch (CarrierException $e) {
            return $e;
        }
        $this->fail('Expected a CarrierException');
    }
}
