<?php

namespace Deva7mad\LaravelCouriersEg\Carriers;

use Deva7mad\LaravelCouriersEg\Data\BookedShipment;
use Deva7mad\LaravelCouriersEg\Data\ShipmentRequest;
use Deva7mad\LaravelCouriersEg\Data\ShippingLabel;
use Deva7mad\LaravelCouriersEg\Data\TrackingUpdate;
use Deva7mad\LaravelCouriersEg\Enums\TrackingStatus;
use Deva7mad\LaravelCouriersEg\Exceptions\CarrierException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;

/**
 * ShipBlu, from https://docs.shipblu.com (quick-start, tutorial, api-reference, and the official
 * Postman collection ShipBluAPI.json). Auth: `Authorization: Api-Key <key>` (merchant dashboard →
 * Integrations). Staging access: email tech@shipblu.com.
 *
 * Fragile: `packages[].fragile` is a real flag; the fragile note also leads each package's description.
 * Declared value and insurance: `declared_value` appears only in the read model, so nothing is sent.
 * Addresses go by ShipBlu's zone id: SHIPBLU_ZONE_MAP maps our governorates to one.
 *
 * TODO(shipblu): cancelling is not documented (only the CANCELLED status is) — cancel() throws until ShipBlu says how.
 * TODO(shipblu): webhooks are not documented anywhere public — poll ShipBlu parcels with track() meanwhile.
 * TODO(shipblu): whether `order_notes` and `declared_value` are writable on create is unverified — not sent.
 * TODO(shipblu): the create response's top-level `id` / `tracking_number` aren't shown in the docs' example;
 *                when the tracking number is missing we read it back with GET /delivery-orders/{id}/.
 */
class ShipBluProvider extends CarrierProvider
{
    public function createShipment(ShipmentRequest $request): BookedShipment
    {
        $zone = ($this->settings['zones'] ?? [])[$request->governorate] ?? null;
        if ($zone === null) {
            throw CarrierException::refused("shipblu create: no ShipBlu zone is mapped for governorate '{$request->governorate}' (SHIPBLU_ZONE_MAP)");
        }
        $body = [
            'customer' => array_filter([
                'full_name' => $request->receiverName,
                'email' => $request->receiverEmail,
                'phone' => $request->receiverPhone,
                'secondary_phone' => $request->receiverSecondPhone,
                'address' => array_filter([
                    'line_1' => $request->addressLine,
                    'line_2' => collect([$request->building, $request->floor, $request->apartment, $request->area])->filter()->join(', ') ?: $request->city,
                    'zone' => (int) $zone,
                ]),
            ]),
            'packages' => [[
                'package_size' => (int) $this->setting('package_size'),
                'description' => mb_substr(self::noted($request->waybillNote, $request->description), 0, 255),
                'fragile' => $request->fragile,
            ]],
            'cash_amount' => $this->major($request->cashOnDelivery),
            'merchant_order_reference' => $request->reference,
        ];

        $response = $this->http->send($this->carrier, 'create', 'POST', $this->url('delivery-orders/'), $this->auth(...), $body);
        if ($response->failed()) {
            throw $this->refused($response, 'create');
        }
        $id = $response->json('id');
        $tracking = $response->json('tracking_number');
        if (! $tracking && $id) {
            $tracking = $this->order((string) $id)['tracking_number'] ?? null;
        }
        if (! $tracking) {
            throw CarrierException::refused('shipblu create: the response carried no tracking number');
        }

        return new BookedShipment($id ? (string) $id : null, (string) $tracking);
    }

    /** One PDF, one label per page (tutorial: `type=pdf`, `one_per_page`). */
    public function getLabel(string $trackingNumber, ?string $externalId): ShippingLabel
    {
        $response = $this->http->send($this->carrier, 'label', 'GET', $this->url('orders/shipping-label/'), $this->auth(...), [
            'tracking_numbers' => $trackingNumber, 'type' => 'pdf', 'one_per_page' => 'True',
        ]);
        if ($response->failed() || ! str_starts_with($response->body(), '%PDF')) {
            throw $this->refused($response, 'label');
        }

        return new ShippingLabel($response->body());
    }

    public function track(string $trackingNumber, ?string $externalId): TrackingUpdate
    {
        if ($externalId === null) {
            throw CarrierException::refused('shipblu track: needs the ShipBlu order id');
        }
        $status = (string) ($this->order($externalId)['status'] ?? '');

        return new TrackingUpdate($trackingNumber, $status, self::mapStatus($status));
    }

    public function cancel(string $trackingNumber, ?string $externalId): void
    {
        throw CarrierException::notImplemented('shipblu', 'cancel');
    }

    public function verifyWebhook(Request $request): bool
    {
        return false; // TODO(shipblu): no documented webhook — nothing is accepted until there is one
    }

    public function parseWebhook(Request $request): array
    {
        return [];
    }

    /** `status` values as listed in the tutorial. */
    public static function statusMap(): array
    {
        return [
            'CREATED' => TrackingStatus::Created,
            'PICKUP_REQUESTED' => TrackingStatus::Created,
            'PICKUP_RESCHEDULED' => TrackingStatus::Created,
            'PICKED_UP' => TrackingStatus::PickedUp,
            'IN_TRANSIT' => TrackingStatus::InTransit,           // in the warehouse
            'EN_ROUTE' => TrackingStatus::InTransit,             // between warehouses
            'OUT_FOR_DELIVERY' => TrackingStatus::OutForDelivery,
            'DELIVERY_ATTEMPTED' => TrackingStatus::DeliveryFailed,
            'DELIVERED' => TrackingStatus::Delivered,
            'RETURN_TO_ORIGIN' => TrackingStatus::Returning,     // refused, failed packaging rules, or out of zone
            'RETURN_REQUESTED' => TrackingStatus::Returning,
            'RETURN_ATTEMPTED' => TrackingStatus::Returning,
            'RETURN_POSTPONED' => TrackingStatus::Returning,
            'OUT_FOR_RETURN' => TrackingStatus::Returning,
            'RETURN_REFUSED' => TrackingStatus::OnHold,          // we refused a return: someone has to sort it out
            'RETURNED' => TrackingStatus::Returned,
            'CANCELLED' => TrackingStatus::Cancelled,
        ];
    }

    /** @return array<string, mixed> GET /delivery-orders/{id}/ */
    private function order(string $id): array
    {
        $response = $this->http->send($this->carrier, 'read', 'GET', $this->url('delivery-orders/'.rawurlencode($id).'/'), $this->auth(...));
        if ($response->failed()) {
            throw $this->refused($response, 'read');
        }

        return (array) $response->json();
    }

    private function auth(PendingRequest $request): PendingRequest
    {
        return $request->withHeaders(['Authorization' => 'Api-Key '.$this->setting('api_key')]);
    }
}
