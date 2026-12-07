<?php

namespace Deva7mad\LaravelCouriersEg\Logging;

/**
 * One HTTP call to a carrier, as CarrierHttp saw it. `request` and `response` are already scrubbed by
 * Redactor (no credentials, no receiver details), so the whole thing is safe to store.
 */
final readonly class CarrierCall
{
    /**
     * @param  array<mixed>|null  $request
     * @param  array<mixed>|null  $response
     */
    public function __construct(
        public string $carrier,
        public string $operation,
        public string $method,
        public string $url,
        public ?array $request,
        public ?int $statusCode,
        public ?array $response,
        /** the connection error when the carrier never answered */
        public ?string $error,
        public int $durationMs,
        /** what CarrierManager::withReference() tied the call to (your shipment id, say) */
        public int|string|null $reference = null,
    ) {}

    public function failed(): bool
    {
        return $this->error !== null || $this->statusCode === null || $this->statusCode >= 400;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
