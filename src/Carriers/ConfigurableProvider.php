<?php

namespace Deva7mad\LaravelCouriersEg\Carriers;

use Carbon\CarbonImmutable;
use Deva7mad\LaravelCouriersEg\CarrierHttp;
use Deva7mad\LaravelCouriersEg\Contracts\ShippingProvider;
use Deva7mad\LaravelCouriersEg\Data\BookedShipment;
use Deva7mad\LaravelCouriersEg\Data\Parcel;
use Deva7mad\LaravelCouriersEg\Data\ShipmentRequest;
use Deva7mad\LaravelCouriersEg\Data\ShippingLabel;
use Deva7mad\LaravelCouriersEg\Data\TrackingUpdate;
use Deva7mad\LaravelCouriersEg\Enums\TrackingStatus;
use Deva7mad\LaravelCouriersEg\Exceptions\CarrierException;
use Deva7mad\LaravelCouriersEg\Learning\StatusLearner;
use Deva7mad\LaravelCouriersEg\Pricing\RateCard;
use Deva7mad\LaravelCouriersEg\Support\Template;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;

/**
 * A courier described entirely in config (`'driver' => 'config'`): its auth, one entry per operation
 * (method, path and body templates, where the answer is), its status words and its webhook. For the
 * small local couriers whose API is a handful of JSON endpoints. See the README for the full shape.
 *
 * Calls go through CarrierHttp like every adapter (logged, scrubbed, 5xx/429/timeouts transient).
 * An operation without an endpoint throws CarrierException::notImplemented.
 */
class ConfigurableProvider implements ShippingProvider
{
    /** @param  array<string, mixed>  $settings  CarrierSettings::for(): base_url, auth, endpoints, statuses, webhook, rate_card, sender… */
    public function __construct(
        protected readonly string $carrier,
        protected readonly array $settings,
        protected readonly CarrierHttp $http,
    ) {}

    public function quote(Parcel $parcel): array
    {
        $card = RateCard::for($this->carrier, $this->settings['rate_card'] ?? null);

        return $card ? [$card->quote($parcel)] : throw CarrierException::notImplemented($this->carrier, 'quote');
    }

    public function createShipment(ShipmentRequest $request): BookedShipment
    {
        return $this->book('create', $request);
    }

    public function createReturnPickup(ShipmentRequest $request): BookedShipment
    {
        return $this->book('return_pickup', $request);
    }

    public function getLabel(string $trackingNumber, ?string $externalId): ShippingLabel
    {
        $endpoint = $this->endpoint('label');
        $response = $this->call('label', $endpoint, $this->context(trackingNumber: $trackingNumber, externalId: $externalId));

        return match ($endpoint['type'] ?? 'pdf') {
            'url' => new ShippingLabel(null, url: (string) $this->read($response, $endpoint, 'url', 'label')),
            'base64' => new ShippingLabel(base64_decode((string) $this->read($response, $endpoint, 'content', 'label'), true) ?: throw CarrierException::refused("{$this->carrier} label: not base64")),
            default => new ShippingLabel($response->body(), $response->header('Content-Type') ?: 'application/pdf'),
        };
    }

    public function track(string $trackingNumber, ?string $externalId): TrackingUpdate
    {
        $endpoint = $this->endpoint('track');
        $response = $this->call('track', $endpoint, $this->context(trackingNumber: $trackingNumber, externalId: $externalId));
        $json = (array) $response->json();
        $code = (string) $this->read($response, $endpoint, 'status', 'track');
        $note = isset($endpoint['note']) ? (string) data_get($json, $endpoint['note']) : null;

        return new TrackingUpdate($trackingNumber, $code, $this->mapStatus($code, $note), self::time(isset($endpoint['occurred_at']) ? data_get($json, $endpoint['occurred_at']) : null), note: $note ?: null);
    }

    public function cancel(string $trackingNumber, ?string $externalId): void
    {
        $this->call('cancel', $this->endpoint('cancel'), $this->context(trackingNumber: $trackingNumber, externalId: $externalId));
    }

    /**
     * `webhook.scheme`: `secret` (the header equals the secret), `hmac_sha256` (hex HMAC of the raw body)
     * or `hmac_sha256_base64`. No webhook config (or no secret) refuses every push.
     */
    public function verifyWebhook(Request $request): bool
    {
        $hook = (array) ($this->settings['webhook'] ?? []);
        $secret = (string) ($hook['secret'] ?? '');
        $given = (string) $request->header((string) ($hook['header'] ?? 'X-Webhook-Secret'));
        if ($secret === '' || $given === '') {
            return false;
        }

        $expected = match ($hook['scheme'] ?? 'secret') {
            'hmac_sha256' => hash_hmac('sha256', $request->getContent(), $secret),
            'hmac_sha256_base64' => base64_encode(hash_hmac('sha256', $request->getContent(), $secret, true)),
            default => $secret,
        };

        return hash_equals($expected, $given);
    }

    /** `webhook.items` names a list of events in the body; without it the body is one event. */
    public function parseWebhook(Request $request): array
    {
        $hook = (array) ($this->settings['webhook'] ?? []);
        $body = (array) $request->json()->all();
        $events = isset($hook['items']) ? (array) data_get($body, $hook['items'], []) : [$body];

        $updates = [];
        foreach ($events as $event) {
            $tracking = (string) data_get($event, $hook['tracking_number'] ?? 'tracking_number');
            $code = (string) data_get($event, $hook['status'] ?? 'status');
            if ($tracking === '' || $code === '') {
                continue;
            }
            $note = isset($hook['note']) ? (string) data_get($event, $hook['note']) : null;
            $at = isset($hook['occurred_at']) ? data_get($event, $hook['occurred_at']) : null;
            $id = isset($hook['event_id']) ? data_get($event, $hook['event_id']) : null;
            $updates[] = new TrackingUpdate($tracking, $code, $this->mapStatus($code, $note), self::time($at),
                $id !== null && $id !== '' ? (string) $id : implode(':', [$tracking, $code, is_scalar($at) ? $at : '']), $note ?: null);
        }

        return $updates;
    }

    public function webhookAcknowledgement(): ?array
    {
        $ack = $this->settings['webhook']['acknowledgement'] ?? null;

        return is_array($ack) ? $ack : null;
    }

    /** Config-only carriers map per instance (mapStatus()); there is no static table. */
    public static function statusMap(): array
    {
        return [];
    }

    /** The carrier's word for a status, matched case-insensitively against `statuses`. */
    public function mapStatus(string $code, ?string $note = null): TrackingStatus
    {
        $table = [];
        foreach ((array) ($this->settings['statuses'] ?? []) as $theirs => $ours) {
            $status = $ours instanceof TrackingStatus ? $ours : TrackingStatus::tryFrom((string) $ours);
            if ($status !== null) {
                $table[mb_strtolower((string) $theirs)] = $status;
            }
        }

        return app(StatusLearner::class)->map($this->carrier, mb_strtolower($code), $table, $note);
    }

    private function book(string $operation, ShipmentRequest $request): BookedShipment
    {
        $endpoint = $this->endpoint($operation);
        $response = $this->call($operation, $endpoint, $this->context(...get_object_vars($request)));
        $tracking = (string) $this->read($response, $endpoint, 'tracking_number', $operation);
        $externalId = isset($endpoint['external_id']) ? data_get($response->json(), $endpoint['external_id']) : null;
        $labelUrl = isset($endpoint['label_url']) ? data_get($response->json(), $endpoint['label_url']) : null;

        return new BookedShipment($externalId !== null ? (string) $externalId : null, $tracking, $labelUrl ? (string) $labelUrl : null);
    }

    /** @return array<string, mixed> */
    private function endpoint(string $operation): array
    {
        $endpoint = $this->settings['endpoints'][$operation] ?? null;

        return is_array($endpoint) && isset($endpoint['path']) ? $endpoint : throw CarrierException::notImplemented($this->carrier, $operation);
    }

    /**
     * @param  array<string, mixed>  $endpoint
     * @param  array<string, mixed>  $context
     */
    private function call(string $operation, array $endpoint, array $context): Response
    {
        $base = (string) ($this->settings['base_url'] ?? '');
        if ($base === '') {
            throw CarrierException::notConfigured($this->carrier);
        }
        $method = strtoupper((string) ($endpoint['method'] ?? 'GET'));
        $url = rtrim($base, '/').'/'.ltrim(Template::path((string) $endpoint['path'], $context), '/');
        $body = Template::fill((array) ($endpoint['body'] ?? $endpoint['query'] ?? []), $context);

        $response = $this->http->send($this->carrier, $operation, $method, $url, $this->authenticate(...), $body, ($endpoint['format'] ?? 'json') === 'form');
        if ($response->clientError()) {
            $message = isset($endpoint['error']) ? (string) data_get($response->json(), $endpoint['error']) : (string) ($response->json('message') ?? $response->json('error') ?? 'HTTP '.$response->status());
            throw CarrierException::refused("{$this->carrier} {$operation}: ".mb_substr($message, 0, 300));
        }
        if (isset($endpoint['success']) && ! data_get($response->json(), $endpoint['success'])) {
            throw CarrierException::refused("{$this->carrier} {$operation}: ".mb_substr((string) ($response->json('message') ?? 'refused'), 0, 300));
        }

        return $response;
    }

    /** `auth.type`: none, bearer (token), header (name, value), basic (username, password) or query (param, value). */
    private function authenticate(PendingRequest $request): PendingRequest
    {
        $auth = (array) ($this->settings['auth'] ?? []);
        $value = fn (string $key) => (string) ($auth[$key] ?? '') ?: throw CarrierException::notConfigured($this->carrier);

        return match ($auth['type'] ?? 'none') {
            'bearer' => $request->withToken($value('token')),
            'header' => $request->withHeaders([$value('name') => $value('value')]),
            'basic' => $request->withBasicAuth($value('username'), $value('password')),
            'query' => $request->withQueryParameters([$value('param') => $value('value')]),
            default => $request,
        };
    }

    /** @param  array<string, mixed>  $endpoint */
    private function read(Response $response, array $endpoint, string $key, string $operation): mixed
    {
        $path = $endpoint[$key] ?? null;
        $value = $path !== null ? data_get($response->json(), $path) : null;

        return $value !== null && $value !== '' ? $value : throw CarrierException::refused("{$this->carrier} {$operation}: no `{$key}` in the answer");
    }

    /** @return array<string, mixed> */
    private function context(mixed ...$values): array
    {
        return Template::context([...$values, 'sender' => (array) ($values['sender'] ?? $this->settings['sender'] ?? []), 'settings' => array_diff_key($this->settings, array_flip(['auth', 'webhook', 'endpoints', 'statuses', 'rate_card']))]);
    }

    private static function time(mixed $value): ?CarbonImmutable
    {
        try {
            return match (true) {
                is_numeric($value) => CarbonImmutable::createFromTimestampMs((int) $value > 9_999_999_999 ? (int) $value : (int) $value * 1000),
                is_string($value) && $value !== '' => CarbonImmutable::parse($value),
                default => null,
            };
        } catch (\Throwable) {
            return null;
        }
    }
}
