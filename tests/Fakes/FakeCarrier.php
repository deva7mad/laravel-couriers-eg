<?php

namespace Deva7mad\LaravelCouriersEg\Tests\Fakes;

use Deva7mad\LaravelCouriersEg\Contracts\ShippingProvider;
use Deva7mad\LaravelCouriersEg\Data\BookedShipment;
use Deva7mad\LaravelCouriersEg\Data\Parcel;
use Deva7mad\LaravelCouriersEg\Data\Quote;
use Deva7mad\LaravelCouriersEg\Data\ShipmentRequest;
use Deva7mad\LaravelCouriersEg\Data\ShippingLabel;
use Deva7mad\LaravelCouriersEg\Data\TrackingUpdate;
use Deva7mad\LaravelCouriersEg\Enums\TrackingStatus;
use Deva7mad\LaravelCouriersEg\Exceptions\CarrierException;
use Illuminate\Http\Request;

/** A carrier whose quote and booking outcome the test decides; it records what it was asked to book. */
class FakeCarrier implements ShippingProvider
{
    /** @var list<ShipmentRequest> */
    public array $booked = [];

    /** @param  list<Quote>|CarrierException  $quotes */
    public function __construct(
        private readonly string $name,
        private readonly array|CarrierException $quotes,
        private readonly ?CarrierException $bookingFails = null,
    ) {}

    public static function priced(string $name, int $total, ?string $courier = null): Quote
    {
        return Quote::priced($name, ['shipping' => $total], 'EGP', '1', false, $courier);
    }

    public function quote(Parcel $parcel): array
    {
        return $this->quotes instanceof CarrierException ? throw $this->quotes : $this->quotes;
    }

    public function createShipment(ShipmentRequest $request): BookedShipment
    {
        $this->booked[] = $request;
        if ($this->bookingFails) {
            throw $this->bookingFails;
        }

        return new BookedShipment(null, strtoupper($this->name).'-1');
    }

    public function createReturnPickup(ShipmentRequest $request): BookedShipment
    {
        throw CarrierException::notImplemented($this->name, 'createReturnPickup');
    }

    public function getLabel(string $trackingNumber, ?string $externalId): ShippingLabel
    {
        return new ShippingLabel('%PDF');
    }

    public function track(string $trackingNumber, ?string $externalId): TrackingUpdate
    {
        return new TrackingUpdate($trackingNumber, 'x', TrackingStatus::InTransit);
    }

    public function cancel(string $trackingNumber, ?string $externalId): void {}

    public function verifyWebhook(Request $request): bool
    {
        return false;
    }

    public function parseWebhook(Request $request): array
    {
        return [];
    }

    public function webhookAcknowledgement(): ?array
    {
        return null;
    }

    public static function statusMap(): array
    {
        return [];
    }
}
