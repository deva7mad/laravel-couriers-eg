<?php

namespace Deva7mad\LaravelCouriersEg\Carriers;

use Deva7mad\LaravelCouriersEg\Data\BookedShipment;
use Deva7mad\LaravelCouriersEg\Data\ShipmentRequest;
use Deva7mad\LaravelCouriersEg\Data\ShippingLabel;
use Deva7mad\LaravelCouriersEg\Data\TrackingUpdate;
use Deva7mad\LaravelCouriersEg\Exceptions\CarrierException;
use Illuminate\Http\Request;

/**
 * R2S Logistics (Cairo, last-mile delivery and fulfilment for e-commerce sellers).
 *
 * TODO(r2s): R2S publishes no API documentation. Its Shopify app ("R2S Shipping") points to
 * r2slogistics.com, which is now a parked domain with no developer section, and no developer portal,
 * API manual or official Postman collection was found anywhere (checked December 2026). One company
 * profile reports R2S as operating from 2016 to 2023, so first confirm the carrier still trades.
 * Nothing here is built until the manual is in hand, so every operation throws and the admin sees
 * "not implemented"; choose another carrier for R2S's stores meanwhile. Needed from R2S:
 *   - the API manual (base URLs for sandbox and production, authentication)
 *   - create-order fields, including COD amount, declared value and any open-package option
 *   - the label / AWB endpoint and its format
 *   - the tracking endpoint and the authoritative status list
 *   - the cancel endpoint
 *   - webhook registration, payload, signature scheme and retry behaviour
 * (Aggregators such as ClickPost list R2S manifest and tracking integrations, but a third party's
 * integration is not R2S's documentation and is not relied on here.)
 */
class R2sProvider extends CarrierProvider
{
    public function createShipment(ShipmentRequest $request): BookedShipment
    {
        throw CarrierException::notImplemented('r2s', 'createShipment');
    }

    public function getLabel(string $trackingNumber, ?string $externalId): ShippingLabel
    {
        throw CarrierException::notImplemented('r2s', 'getLabel');
    }

    public function track(string $trackingNumber, ?string $externalId): TrackingUpdate
    {
        throw CarrierException::notImplemented('r2s', 'track');
    }

    public function cancel(string $trackingNumber, ?string $externalId): void
    {
        throw CarrierException::notImplemented('r2s', 'cancel');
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
