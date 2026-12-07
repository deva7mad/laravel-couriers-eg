<?php

namespace Deva7mad\LaravelCouriersEg\Carriers;

use Deva7mad\LaravelCouriersEg\Data\BookedShipment;
use Deva7mad\LaravelCouriersEg\Data\ShipmentRequest;
use Deva7mad\LaravelCouriersEg\Data\ShippingLabel;
use Deva7mad\LaravelCouriersEg\Data\TrackingUpdate;
use Deva7mad\LaravelCouriersEg\Exceptions\CarrierException;
use Illuminate\Http\Request;

/**
 * Khazenly (Cairo: warehousing, fulfilment and last-mile delivery for e-commerce).
 *
 * TODO(khazenly): Khazenly publishes no API documentation. khazenly.com has no developer, API or
 * integrations section, api.khazenly.com answers 404 on every documentation path tried, and its only
 * public integration is its own Shopify app (June 2025), which syncs orders, stock and statuses from
 * inside Shopify (checked December 2026). Khazenly is fulfilment-first: it ships from stock held in
 * its warehouse, so a booking may need SKUs Khazenly already stores rather than a pickup from the
 * seller. Nothing here is built until the manual is in hand, so every operation throws and the admin
 * sees "not implemented"; choose another carrier meanwhile. Needed from Khazenly:
 *   - the API manual (base URLs for sandbox and production, authentication)
 *   - create-order fields: whether it takes a seller pickup or only orders against stored SKUs,
 *     COD amount, declared value
 *   - the label / AWB endpoint and its format (or whether Khazenly prints its own)
 *   - the tracking endpoint and the authoritative status list
 *   - the cancel endpoint
 *   - webhook registration, payload, signature scheme and retry behaviour
 */
class KhazenlyProvider extends CarrierProvider
{
    public function createShipment(ShipmentRequest $request): BookedShipment
    {
        throw CarrierException::notImplemented('khazenly', 'createShipment');
    }

    public function getLabel(string $trackingNumber, ?string $externalId): ShippingLabel
    {
        throw CarrierException::notImplemented('khazenly', 'getLabel');
    }

    public function track(string $trackingNumber, ?string $externalId): TrackingUpdate
    {
        throw CarrierException::notImplemented('khazenly', 'track');
    }

    public function cancel(string $trackingNumber, ?string $externalId): void
    {
        throw CarrierException::notImplemented('khazenly', 'cancel');
    }

    public function verifyWebhook(Request $request): bool
    {
        return false;
    }

    public function parseWebhook(Request $request): array
    {
        return [];
    }

    public static function statusMap(): array
    {
        return [];
    }
}
