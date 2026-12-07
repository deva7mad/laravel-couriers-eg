<?php

namespace Deva7mad\LaravelCouriersEg\Data;

use Deva7mad\LaravelCouriersEg\Enums\Carrier;
use Deva7mad\LaravelCouriersEg\Money;

/**
 * What one carrier (and, behind an aggregator, one courier) would charge for one parcel, VAT
 * included, line by line (minor units): shipping, size, postal, cod, insurance, open, vat. An
 * unavailable quote carries why (a key under couriers-eg::couriers.quote_reasons) instead of a total.
 */
final readonly class Quote
{
    /** @param  array<string, int>  $lines */
    public function __construct(
        /** the carrier's key ("bosta", or a carrier you registered) */
        public string $carrier,
        public ?string $courier,
        public bool $available,
        public array $lines = [],
        public string $currency = 'EGP',
        public ?string $zone = null,
        public bool $estimated = false,
        /** rate_card (our contract prices) or live (the carrier's pricing API) */
        public string $source = 'rate_card',
        public ?string $reason = null,
    ) {}

    /** @param  array<string, int>  $lines */
    public static function priced(Carrier|string $carrier, array $lines, string $currency, ?string $zone, bool $estimated, ?string $courier = null, string $source = 'rate_card'): self
    {
        return new self($carrier instanceof Carrier ? $carrier->value : $carrier, $courier, true, array_filter($lines), $currency, $zone, $estimated, $source);
    }

    public static function unavailable(Carrier|string $carrier, string $reason, ?string $courier = null, ?string $zone = null): self
    {
        return new self($carrier instanceof Carrier ? $carrier->value : $carrier, $courier, false, zone: $zone, reason: $reason);
    }

    public function total(): ?Money
    {
        return $this->available ? Money::of(array_sum($this->lines), $this->currency) : null;
    }

    /** Carrier and courier as one key ("bosta", "sideup:pdc"), for pickers. */
    public function key(): string
    {
        return $this->carrier.($this->courier ? ":{$this->courier}" : '');
    }

    /** @return array{carrier: string, courier: ?string, available: bool, total: ?int, lines: array<string, int>, currency: string, zone: ?string, estimated: bool, source: string, reason: ?string} */
    public function toArray(): array
    {
        return [
            'carrier' => $this->carrier,
            'courier' => $this->courier,
            'available' => $this->available,
            'total' => $this->total()?->minor,
            'lines' => $this->lines,
            'currency' => $this->currency,
            'zone' => $this->zone,
            'estimated' => $this->estimated,
            'source' => $this->source,
            'reason' => $this->reason,
        ];
    }
}
