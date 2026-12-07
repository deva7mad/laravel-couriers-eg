<?php

namespace Deva7mad\LaravelCouriersEg\Enums;

/**
 * The carriers this package ships an adapter for. The value is the key under
 * `config('couriers-eg.carriers')` and the `{carrier}` in the webhook URL.
 *
 * SideUp is an aggregator: one adapter books several couriers, so with it the courier is a
 * parameter (ShipmentRequest::$courier, couriers()) rather than another adapter.
 */
enum Carrier: string
{
    case Bosta = 'bosta';
    case Jnt = 'jnt';
    case Mylerz = 'mylerz';
    case ShipBlu = 'shipblu';
    case Turbo = 'turbo';
    case Aramex = 'aramex';
    case SideUp = 'sideup';
    case Dhl = 'dhl';
    case Fedex = 'fedex';
    case Ups = 'ups';
    case Smsa = 'smsa';
    case Naqel = 'naqel';
    case Imile = 'imile';
    case Speedaf = 'speedaf';
    case R2s = 'r2s';
    case EgyptPost = 'egypt_post';
    case Khazenly = 'khazenly';
    case Fincart = 'fincart';

    public function label(): string
    {
        return __("couriers-eg::couriers.carriers.{$this->value}");
    }

    /** @return list<string> the couriers behind an aggregator (labels under couriers.couriers); empty for a direct carrier */
    public function couriers(): array
    {
        return $this === self::SideUp ? ['pdc', 'jnt', 'fedex', 'aramex', 'mylerz', 'smsa'] : [];
    }

    /** "SideUp · PDC", or just the carrier. */
    public function labelWith(?string $courier): string
    {
        return $courier && in_array($courier, $this->couriers(), true) ? $this->label().' · '.__("couriers-eg::couriers.couriers.$courier") : $this->label();
    }
}
