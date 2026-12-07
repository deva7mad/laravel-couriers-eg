<?php

namespace Deva7mad\LaravelCouriersEg\Carriers;

use Deva7mad\LaravelCouriersEg\Data\BookedShipment;
use Deva7mad\LaravelCouriersEg\Data\ShipmentRequest;
use Deva7mad\LaravelCouriersEg\Data\ShippingLabel;
use Deva7mad\LaravelCouriersEg\Data\TrackingUpdate;
use Deva7mad\LaravelCouriersEg\Exceptions\CarrierException;
use Illuminate\Http\Request;

/**
 * Turbo Logistics (turbo.info / turbo-logistics.com, Cairo).
 *
 * TODO(turbo): Turbo publishes no merchant API manual: turbo.info/developers offers "APIs Manuals"
 * only after registering for its developers program. Nothing here is built until that manual is in
 * hand, so every operation throws and the admin sees "not implemented"; choose another carrier for
 * Turbo's stores meanwhile. Needed from Turbo:
 *   - the API manual (base URLs for sandbox and production, authentication)
 *   - create-order fields, including any fragile flag, declared value and insurance option
 *   - the label / AWB endpoint and its format
 *   - the tracking endpoint and the authoritative status list
 *   - the cancel endpoint
 *   - webhook registration, payload, signature scheme and retry behaviour
 * (Turbo's own WooCommerce plugin calls POST /external-api/add-order, but a plugin's code is not
 * documentation and is not relied on here.)
 */
class TurboProvider extends CarrierProvider
{
    public function createShipment(ShipmentRequest $request): BookedShipment
    {
        throw CarrierException::notImplemented('turbo', 'createShipment');
    }

    public function getLabel(string $trackingNumber, ?string $externalId): ShippingLabel
    {
        throw CarrierException::notImplemented('turbo', 'getLabel');
    }

    public function track(string $trackingNumber, ?string $externalId): TrackingUpdate
    {
        throw CarrierException::notImplemented('turbo', 'track');
    }

    public function cancel(string $trackingNumber, ?string $externalId): void
    {
        throw CarrierException::notImplemented('turbo', 'cancel');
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
