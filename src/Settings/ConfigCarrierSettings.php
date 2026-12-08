<?php

namespace Deva7mad\LaravelCouriersEg\Settings;

use Deva7mad\LaravelCouriersEg\Contracts\CarrierSettings;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;

/**
 * Reads `couriers-eg.carriers.<carrier>`. Outside APP_ENV=production the sandbox set is always used,
 * whatever `mode` says (unless `sandbox_outside_production` is off), so a developer's machine or a
 * staging server can't book a real parcel by accident.
 */
class ConfigCarrierSettings implements CarrierSettings
{
    private const ENVIRONMENTS = ['sandbox', 'production'];

    public function __construct(private readonly Repository $config, private readonly Application $app) {}

    public function for(string $carrier): array
    {
        $all = (array) $this->config->get("couriers-eg.carriers.{$carrier}", []);
        $shared = array_diff_key($all, array_flip([...self::ENVIRONMENTS, 'mode', 'by_hand']));

        return [
            'sender' => (array) $this->config->get('couriers-eg.sender', []),
            'rate_card' => $this->config->get("couriers-eg.rate_cards.{$carrier}") ?: null,
            ...$shared,
            ...(array) ($all[$this->environment($carrier)] ?? []),
        ];
    }

    public function environment(string $carrier): string
    {
        $wantsProduction = $this->config->get("couriers-eg.carriers.{$carrier}.mode") === 'production';
        $allowed = $this->app->environment('production') || ! $this->config->get('couriers-eg.sandbox_outside_production', true);

        return $wantsProduction && $allowed ? 'production' : 'sandbox';
    }

    public function booksByHand(string $carrier): bool
    {
        return (bool) $this->config->get("couriers-eg.carriers.{$carrier}.by_hand", false);
    }
}
