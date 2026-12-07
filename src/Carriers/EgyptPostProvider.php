<?php

namespace Deva7mad\LaravelCouriersEg\Carriers;

use Deva7mad\LaravelCouriersEg\Data\BookedShipment;
use Deva7mad\LaravelCouriersEg\Data\ShipmentRequest;
use Deva7mad\LaravelCouriersEg\Data\ShippingLabel;
use Deva7mad\LaravelCouriersEg\Data\TrackingUpdate;
use Deva7mad\LaravelCouriersEg\Exceptions\CarrierException;
use Illuminate\Http\Request;

/**
 * Egypt Post (the national postal operator).
 *
 * TODO(egypt_post): Egypt Post publishes no merchant API documentation. egyptpost.gov.eg has no
 * developer or API section (and refuses automated requests), and merchants book through its own
 * channels (post offices and the "Wassalha" app) rather than a documented API (checked December 2026).
 * Tracking aggregators (AfterShip, TrackingMore) list Egypt Post, but that access is their own
 * arrangement, not a published Egypt Post API. Nothing here is built until a manual is in hand, so
 * every operation throws and the admin sees "not implemented"; choose another carrier meanwhile.
 * Needed from Egypt Post (its e-commerce unit, or the PDC affiliate that handles B2C delivery):
 *   - the API manual (base URLs for sandbox and production, authentication, contract account)
 *   - create-shipment fields, including COD amount, declared value and insurance
 *   - the label / barcode endpoint and its format
 *   - the tracking endpoint and the authoritative status list
 *   - the cancel endpoint
 *   - any push notification: registration, payload, authentication and retry behaviour
 * (A third-party Packagist driver states Egypt Post exposes no public create-shipment API; that
 * matches what was found, but it is not documentation and is not relied on here.)
 */
class EgyptPostProvider extends CarrierProvider
{
    public function createShipment(ShipmentRequest $request): BookedShipment
    {
        throw CarrierException::notImplemented('egypt_post', 'createShipment');
    }

    public function getLabel(string $trackingNumber, ?string $externalId): ShippingLabel
    {
        throw CarrierException::notImplemented('egypt_post', 'getLabel');
    }

    public function track(string $trackingNumber, ?string $externalId): TrackingUpdate
    {
        throw CarrierException::notImplemented('egypt_post', 'track');
    }

    public function cancel(string $trackingNumber, ?string $externalId): void
    {
        throw CarrierException::notImplemented('egypt_post', 'cancel');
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
