<?php

namespace Deva7mad\LaravelCouriersEg;

use Deva7mad\LaravelCouriersEg\Contracts\CallLogger;
use Deva7mad\LaravelCouriersEg\Enums\Carrier;
use Deva7mad\LaravelCouriersEg\Exceptions\CarrierException;
use Deva7mad\LaravelCouriersEg\Logging\CarrierCall;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The one way adapters reach a carrier: a timeout, and a CallLogger entry for every call (scrubbed by
 * Redactor). A carrier that is down, times out, rate-limits us or answers 5xx becomes a transient
 * CarrierException, worth retrying; anything else comes back as the Response for the adapter to read
 * (a 4xx is the adapter's to turn into CarrierException::refused).
 *
 * Bound scoped (Octane-safe): `withReference()` ties the log entries of one booking to your record for
 * the length of the callback only.
 */
class CarrierHttp
{
    private int|string|null $reference = null;

    public function __construct(private readonly CallLogger $logger, private readonly int $timeout = 20) {}

    /**
     * @template T
     *
     * @param  callable(): T  $call
     * @return T
     */
    public function withReference(int|string|null $reference, callable $call): mixed
    {
        [$was, $this->reference] = [$this->reference, $reference];
        try {
            return $call();
        } finally {
            $this->reference = $was;
        }
    }

    /**
     * @param  callable(PendingRequest): PendingRequest  $configure  headers, auth, body format
     * @param  array<string, mixed>  $body  json (or form, when $asForm) body
     * @param  array<string, mixed>|null  $logBody  what to log instead of $body (J&T's body is a JSON string inside a form)
     */
    public function send(Carrier|string $carrier, string $operation, string $method, string $url, callable $configure, array $body = [], bool $asForm = false, ?array $logBody = null): Response
    {
        $carrier = $carrier instanceof Carrier ? $carrier->value : $carrier;
        $method = strtoupper($method);
        $started = hrtime(true);
        $request = $configure(Http::timeout($this->timeout)->acceptJson());
        $request = $asForm ? $request->asForm() : $request;
        $options = $method === 'GET' ? ['query' => $body] : ($asForm ? ['form_params' => $body] : ['json' => $body]);
        $requestLog = Redactor::scrub($logBody ?? $body) ?: null;
        $loggedUrl = mb_substr($url, 0, 500);

        try {
            $response = $request->send($method, $url, $body === [] ? [] : $options);
        } catch (ConnectionException $e) {
            $this->logger->log(new CarrierCall($carrier, $operation, $method, $loggedUrl, $requestLog, null, null, mb_substr($e->getMessage(), 0, 500), $this->ms($started), $this->reference));
            throw CarrierException::down("{$carrier} {$operation}: ".$e->getMessage());
        }

        $this->logger->log(new CarrierCall($carrier, $operation, $method, $loggedUrl, $requestLog, $response->status(), $this->responseForLog($response), null, $this->ms($started), $this->reference));
        // SOAP services answer every fault with HTTP 500; a Client fault is our request, not an outage
        if ($response->serverError() && preg_match('~<(?:\w+:)?faultcode>(?:\w+:)?Client</(?:\w+:)?faultcode>.*?<(?:\w+:)?faultstring[^>]*>(.*?)</~s', $response->body(), $fault)) {
            throw CarrierException::refused("{$carrier} {$operation}: ".mb_substr(html_entity_decode($fault[1]), 0, 300));
        }
        if ($response->serverError() || $response->status() === 429) {
            throw CarrierException::down("{$carrier} {$operation}: HTTP {$response->status()}");
        }

        return $response;
    }

    /** @return array<mixed>|null */
    private function responseForLog(Response $response): ?array
    {
        $json = $response->json();
        if (is_array($json)) {
            return Redactor::scrub($json);
        }
        $body = $response->body();

        return $body === '' ? null : ['body' => Redactor::scrub($body)];
    }

    private function ms(int $started): int
    {
        return (int) ((hrtime(true) - $started) / 1_000_000);
    }
}
