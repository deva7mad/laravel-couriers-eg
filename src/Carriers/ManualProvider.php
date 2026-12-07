<?php

namespace Deva7mad\LaravelCouriersEg\Carriers;

use Deva7mad\LaravelCouriersEg\Data\BookedShipment;
use Deva7mad\LaravelCouriersEg\Data\ShipmentRequest;
use Deva7mad\LaravelCouriersEg\Data\ShippingLabel;
use Deva7mad\LaravelCouriersEg\Data\TrackingUpdate;
use Deva7mad\LaravelCouriersEg\Exceptions\CarrierException;
use Illuminate\Http\Request;

/**
 * A carrier you have a contract with but no API access to yet (`by_hand` in its settings): the
 * parcel is booked at the carrier by hand, someone types its tracking number into your app, and the
 * order is moved by hand as it travels. Prices come from the
 * contract's rate card (CarrierProvider::quote), so it still competes for "cheapest".
 *
 * Switching `by_hand` off makes CarrierManager build the carrier's own adapter again. The operations
 * below refuse loudly if anything calls them.
 */
class ManualProvider extends CarrierProvider
{
    public function createShipment(ShipmentRequest $request): BookedShipment
    {
        throw $this->byHand('createShipment');
    }

    public function getLabel(string $trackingNumber, ?string $externalId): ShippingLabel
    {
        throw $this->byHand('getLabel');
    }

    public function track(string $trackingNumber, ?string $externalId): TrackingUpdate
    {
        throw $this->byHand('track');
    }

    public function cancel(string $trackingNumber, ?string $externalId): void
    {
        throw $this->byHand('cancel');
    }

    /** Nothing pushes without an API. */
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

    private function byHand(string $what): CarrierException
    {
        return new CarrierException("{$this->carrier->value}: {$what} is done by hand (no API access)", false, 'carrier_by_hand');
    }
}
