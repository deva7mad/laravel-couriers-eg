<?php

namespace Deva7mad\LaravelCouriersEg\Contracts;

use Deva7mad\LaravelCouriersEg\Data\BookedShipment;
use Deva7mad\LaravelCouriersEg\Data\Parcel;
use Deva7mad\LaravelCouriersEg\Data\Quote;
use Deva7mad\LaravelCouriersEg\Data\ShipmentRequest;
use Deva7mad\LaravelCouriersEg\Data\ShippingLabel;
use Deva7mad\LaravelCouriersEg\Data\TrackingUpdate;
use Deva7mad\LaravelCouriersEg\Enums\TrackingStatus;
use Deva7mad\LaravelCouriersEg\Exceptions\CarrierException;
use Illuminate\Http\Request;

/**
 * One courier's API. Each carrier has exactly one adapter (Deva7mad\LaravelCouriersEg\Carriers), built only from
 * that carrier's official documentation: a field the docs don't name is left out, and an operation
 * they don't cover throws CarrierException::notImplemented with a TODO in the adapter.
 *
 * Every call throws CarrierException on failure (transient or not) and never anything else, so
 * your app can decide between retrying (`transient`) and telling an admin.
 */
interface ShippingProvider
{
    /**
     * What the parcel would cost, everything included (shipping, size or weight, postal, COD, insurance, VAT).
     * A carrier we have a contract with prices from its rate card (RateCard); an aggregator asks its pricing
     * API and answers one quote per courier. A carrier with neither throws CarrierException::notImplemented.
     *
     * @return list<Quote>
     */
    public function quote(Parcel $parcel): array;

    /** Book the parcel. */
    public function createShipment(ShipmentRequest $request): BookedShipment;

    /**
     * Book a pickup of a returned parcel from the customer, back to you.
     * Only carriers that document one implement it; the rest throw CarrierException::notImplemented.
     */
    public function createReturnPickup(ShipmentRequest $request): BookedShipment;

    /** The label / airway bill to print and stick on the parcel. */
    public function getLabel(string $trackingNumber, ?string $externalId): ShippingLabel;

    /** The latest status, for polling and for carriers that don't push. */
    public function track(string $trackingNumber, ?string $externalId): TrackingUpdate;

    /** Call the parcel off at the carrier. */
    public function cancel(string $trackingNumber, ?string $externalId): void;

    /**
     * Whether an incoming webhook really comes from the carrier: its signature when it signs, else the
     * shared secret it lets us configure. False rejects the call (401) before anything is parsed.
     */
    public function verifyWebhook(Request $request): bool;

    /** @return list<TrackingUpdate> the updates one webhook call carries (usually one) */
    public function parseWebhook(Request $request): array;

    /**
     * The exact body the carrier's push protocol expects back, when it expects one (J&T does);
     * null answers with our usual empty success.
     *
     * @return array<string, mixed>|null
     */
    public function webhookAcknowledgement(): ?array;

    /**
     * The explicit mapping from the carrier's status codes to ours: every code its docs list, and
     * nothing guessed. A code missing here maps to TrackingStatus::Unknown and is flagged.
     *
     * @return array<array-key, TrackingStatus>  carrier code => status (numeric codes such as "10" become int keys; lookups cast to string)
     */
    public static function statusMap(): array;
}
