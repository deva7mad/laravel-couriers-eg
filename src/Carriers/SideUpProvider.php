<?php

namespace Deva7mad\LaravelCouriersEg\Carriers;

use Deva7mad\LaravelCouriersEg\Contracts\ListsAreas;
use Deva7mad\LaravelCouriersEg\Data\Area;
use Deva7mad\LaravelCouriersEg\Data\BookedShipment;
use Deva7mad\LaravelCouriersEg\Data\Parcel;
use Deva7mad\LaravelCouriersEg\Data\ShipmentRequest;
use Deva7mad\LaravelCouriersEg\Data\ShippingLabel;
use Deva7mad\LaravelCouriersEg\Data\TrackingUpdate;
use Deva7mad\LaravelCouriersEg\Enums\Governorate;
use Deva7mad\LaravelCouriersEg\Enums\TrackingStatus;
use Deva7mad\LaravelCouriersEg\Exceptions\CarrierException;
use Deva7mad\LaravelCouriersEg\Pricing\SideUpRateCard;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * SideUp (eg.sideup.co), an aggregator: one API books PDC, J&T, FedEx, Aramex, Mylerz and SMSA, so the
 * courier is a parameter (ShipmentRequest::$courier, Carrier::couriers()) and not another adapter.
 * Built from SideUp's API guide (https://eg.sideup.co/sideup-api-doc-guide/, Merchant API) and checked
 * against the live account on 2026-11-24.
 *
 * Auth: the Merchant API token the portal generates, as `Authorization: Bearer` (the guide's 1-hour
 * /merchants/login token works the same way; the portal's is long-lived, so no login or refresh here).
 * Pricing: SideUp's price list as our rate card (SideUpRateCard), not its Pricing Service, which needs the
 * merchant's password through a separate OAuth grant.
 *
 * Address: every order needs SideUp's `area_id`. Our governorate maps to SideUp's city (CITY_IDS, from
 * GET /city), and the town the shopper typed is matched to that city's areas (GET /city/{id}/areas, Arabic,
 * cached a day); unmatched, the area named after the governorate stands in (دمياط, القليوبية…), else the
 * booking is refused rather than sent to a guessed area.
 *
 * Fragile: SideUp has no fragile flag, so the fragile note leads `item_description` and is the `order_notes`.
 * Declared value / insurance: no per-order field in the guide, so nothing is sent.
 *
 * Live, unlike the guide (2026-11-24 test order 1205059): create answers `data.order_id` with no tracking code
 * (the shipment code stands in as ours; the courier's number shows on the order as `courier_track_code`); the
 * order list carries the status as `status` in words ("To Be Picked"), read here as the guide's snake_case code.
 * Booking with no `courier` on a new account is refused ("zone not Found"), so name one (default_courier).
 *
 * TODO(sideup): the guide documents no webhooks: poll SideUp parcels with track(), pushes are refused.
 * TODO(sideup): no single-order read: track() searches the order list by keyword (shipment code) and picks ours by
 *               id; a cancelled order drops out of that list, so tracking one is refused (it is already final here).
 */
class SideUpProvider extends CarrierProvider implements ListsAreas
{
    /** Our governorate → SideUp's city id (GET /city). Cairo and Giza are one city at SideUp; North Sinai has none. */
    private const CITY_IDS = [
        'cairo' => 30, 'giza' => 30, 'alexandria' => 1, 'aswan' => 18, 'asyut' => 14, 'beheira' => 9, 'beni_suef' => 11,
        'dakahlia' => 6, 'damietta' => 10, 'sharqia' => 8, 'faiyum' => 12, 'gharbia' => 29, 'ismailia' => 2,
        'kafr_el_sheikh' => 7, 'luxor' => 17, 'matrouh' => 21, 'minya' => 13, 'monufia' => 5, 'new_valley' => 22,
        'port_said' => 3, 'qalyubia' => 55, 'qena' => 16, 'red_sea' => 60, 'sohag' => 15, 'south_sinai' => 64, 'suez' => 4,
    ];

    /** Our courier keys (Carrier::couriers) → SideUp's courier names (GET /courier). */
    private const COURIERS = ['pdc' => 'PDC', 'jnt' => 'Jt', 'fedex' => 'Fedex', 'aramex' => 'Aramex', 'mylerz' => 'Mylerz', 'smsa' => 'SMSA'];

    /** One quote per courier from the price list (SideUpRateCard). */
    public function quote(Parcel $parcel): array
    {
        $card = isset($this->settings['rate_card']) ? new SideUpRateCard($this->settings['rate_card']) : null;

        return $card ? $card->quotes($parcel) : throw CarrierException::notImplemented('sideup', 'quote');
    }

    public function createShipment(ShipmentRequest $request): BookedShipment
    {
        return $this->book($request, false, 'create');
    }

    /** `reverse_order: 1` on the same create call: the courier collects the parcel from the shopper and brings it back. */
    public function createReturnPickup(ShipmentRequest $request): BookedShipment
    {
        return $this->book($request, true, 'create_return');
    }

    public static function booksReturnPickups(): bool
    {
        return true;
    }

    private function book(ShipmentRequest $request, bool $returning, string $operation): BookedShipment
    {
        $areaId = $this->areaId($request);
        if ($areaId === null) {
            throw CarrierException::refused("sideup {$operation}: no SideUp area matches the shopper's town in governorate '{$request->governorate}'");
        }
        $courier = self::COURIERS[$request->courier ?? $this->optional('default_courier') ?? ''] ?? null;
        $cod = $returning ? 0 : $request->cashOnDelivery->minor;
        $body = array_filter([
            'shipment_code' => $request->reference,
            'name' => $request->receiverName,
            'phone' => self::localPhone($request->receiverPhone),
            'receiver_extra_phone' => $request->receiverSecondPhone ? self::localPhone($request->receiverSecondPhone) : null,
            'address' => collect([$request->addressLine, $request->building, $request->floor, $request->apartment, $request->locality ?? $request->area])->filter()->join(', '),
            'area_id' => $areaId,
            // where and from whom it is collected, when it isn't the account's own pickup address (the API takes no street)
            'pickup_area_id' => ! $returning && ctype_digit((string) $request->pickupLocationId) ? (int) $request->pickupLocationId : null,
            'pickup_phone' => ! $returning && filled($request->sender['phone'] ?? null) ? self::localPhone($request->sender['phone']) : null,
            'senderDetails' => $returning ? null : ($request->sender['name'] ?? null),
            'courier' => $courier,
            'weight' => $request->weightGrams ? round($request->weightGrams / 1000, 2) : null,
            'total_cash_collection' => round($cod / 100, 2),
            'zero_cash_collection' => $cod === 0,
            'item_description' => mb_substr(self::noted($request->waybillNote, $request->description), 0, 255),
            'order_notes' => self::noted($request->waybillNote, $request->allowOpen ? BostaProvider::ALLOW_OPEN_NOTE : '', ' / '),
            'reverse_order' => $returning ? 1 : null,
        ], fn ($v) => $v !== null && $v !== '');

        $response = $this->http->send($this->carrier, $operation, 'POST', $this->url('order/store'), $this->auth(...), $body);
        // the live API answers `data.order_id` (and no tracking_code until a courier has one); the guide shows `data.id`
        $id = $response->json('data.order_id') ?? $response->json('data.id');
        if ($response->failed() || ! $id) {
            throw $this->refused($response, $operation, $this->errors($response));
        }

        return new BookedShipment((string) $id, (string) ($response->json('data.tracking_code') ?: $response->json('data.shipment_code') ?: $request->reference));
    }

    /** SideUp's airway bill is an HTML page made to be printed (GET orders/{id}/printSingleBillIframe). */
    public function getLabel(string $trackingNumber, ?string $externalId): ShippingLabel
    {
        $response = $this->http->send($this->carrier, 'label', 'GET', $this->url('orders/'.rawurlencode($this->orderId($externalId, 'label')).'/printSingleBillIframe'), $this->auth(...));
        if ($response->failed() || ! str_contains(strtolower($response->body()), '<html')) {
            throw $this->refused($response, 'label');
        }

        return new ShippingLabel($response->body(), 'text/html');
    }

    public function track(string $trackingNumber, ?string $externalId): TrackingUpdate
    {
        $id = $this->orderId($externalId, 'track');
        $response = $this->http->send($this->carrier, 'track', 'GET', $this->url('order'), $this->auth(...), ['keyword' => $trackingNumber, 'per_page' => 10]);
        if ($response->failed()) {
            throw $this->refused($response, 'track');
        }
        $order = collect((array) $response->json('data.items'))->first(fn ($item) => is_array($item) && (string) ($item['id'] ?? '') === $id);
        if ($order === null) {
            throw CarrierException::refused("sideup track: order {$id} is not in SideUp's order list");
        }
        $status = (string) ($order['status'] ?? $order['shipment_status'] ?? '');

        return new TrackingUpdate($trackingNumber, $status, self::mapStatus(self::statusCode($status)));
    }

    /** Only while the order is to_be_assigned or to_be_picked: once collected, SideUp refuses and a reverse order is the way back. */
    public function cancel(string $trackingNumber, ?string $externalId): void
    {
        $response = $this->http->send($this->carrier, 'cancel', 'POST', $this->url('orders/'.rawurlencode($this->orderId($externalId, 'cancel')).'/cancelNormalOrder'), $this->auth(...));
        if ($response->failed()) {
            throw $this->refused($response, 'cancel', $this->errors($response));
        }
    }

    /** The guide documents no webhooks: nothing is accepted. */
    public function verifyWebhook(Request $request): bool
    {
        return false;
    }

    public function parseWebhook(Request $request): array
    {
        return [];
    }

    /** `shipment_status` values as the guide names them (create, cancel, and the order list's filter statistics). */
    public static function statusMap(): array
    {
        return [
            'to_be_assigned' => TrackingStatus::Created,     // booked, no courier yet
            'courier_pending' => TrackingStatus::Created,    // waiting on the courier
            'to_be_picked' => TrackingStatus::Created,       // assigned, waiting for the pickup
            'ready_to_be_picked' => TrackingStatus::Created,
            'to_be_delivered' => TrackingStatus::InTransit,  // with the courier
            'delivered' => TrackingStatus::Delivered,
            'returned' => TrackingStatus::Returned,
            'cancelled' => TrackingStatus::Cancelled,
            'needs_action' => TrackingStatus::OnHold,        // SideUp asks the merchant to act
        ];
    }

    /** "To Be Picked" (the live order list) and "to_be_picked" (the guide) are one code: lower case, words joined by `_`. */
    private static function statusCode(string $status): string
    {
        return (string) preg_replace('/[\s-]+/', '_', mb_strtolower(trim($status)));
    }

    /**
     * SideUp's area for the parcel: the shopper's town (or area) by name among the city's areas, else the
     * area named after the governorate. Null when the governorate has no SideUp city or nothing matches.
     */
    private function areaId(ShipmentRequest $request): ?int
    {
        if (isset($request->destination['area_id'])) {
            return (int) $request->destination['area_id'];
        }
        $cityId = self::CITY_IDS[$request->governorate] ?? null;
        if ($cityId === null) {
            return null;
        }
        $areas = $this->cityAreas($cityId);
        $fallback = Governorate::tryFrom((string) $request->governorate)?->label('ar');
        foreach (array_filter([$request->locality, $request->area, $fallback]) as $typed) {
            $needle = self::plainPlaceName($typed);
            foreach ($areas as $id => $name) {
                if ($needle !== '' && self::plainPlaceName($name) === $needle) {
                    return (int) $id;
                }
            }
        }

        return null;
    }

    /** SideUp's areas in one of our governorates (GET /city/{id}/areas), each bookable by `area_id`. Cairo and Giza share one list. */
    public function areas(string $governorate): array
    {
        $cityId = self::CITY_IDS[$governorate] ?? null;
        if ($cityId === null) {
            return [];
        }
        $areas = [];
        foreach ($this->cityAreas($cityId) as $id => $name) {
            $areas[] = new Area((string) $id, (string) $name, destination: ['area_id' => (string) $id]);
        }

        return $areas;
    }

    /**
     * One city's areas, id => name (GET /city/{id}/areas, cached a day). A failed or empty answer isn't kept.
     *
     * @return array<int, string>
     */
    private function cityAreas(int $cityId): array
    {
        $key = 'sideup:areas:'.md5($this->setting('base_url').$cityId);
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }
        $response = $this->http->send($this->carrier, 'areas', 'GET', $this->url("city/{$cityId}/areas"), $this->auth(...));
        $areas = $response->successful() ? collect((array) $response->json('data'))->filter(fn ($a) => is_array($a) && isset($a['id'], $a['name']))->pluck('name', 'id')->all() : [];
        if ($areas !== []) {
            Cache::put($key, $areas, now()->addDay());
        }

        return $areas;
    }

    private function orderId(?string $externalId, string $operation): string
    {
        return $externalId ?: throw CarrierException::refused("sideup {$operation}: needs the SideUp order id");
    }

    /**
     * SideUp's reason for a refusal: its validation bag ("errors": {field: [messages]}) flattened, else the
     * `error` / `status.message` it puts a refusal in (e.g. 403 agreements_required: the account still has to
     * accept the platform agreement and pick an insurance plan on the portal), else the messages listed in
     * `data`; null leaves it to `message`.
     */
    private function errors(Response $response): ?string
    {
        $errors = $response->json('errors');
        if (is_array($errors) && $errors !== []) {
            return collect($errors)->flatten()->join(' ');
        }
        $error = $response->json('error') ?? $response->json('status.message');
        if (is_string($error) && $error !== '') {
            return $error;
        }
        // a 400 can carry its reason as a list in `data` ("zone not Found , 3 from area: … to area: …": no route)
        $data = $response->json('data');

        return is_array($data) && $data !== [] && array_is_list($data) && collect($data)->every(fn ($v) => is_string($v)) ? implode(' ', $data) : null;
    }

    /** SideUp's examples use the local 11-digit form (01xxxxxxxxx); our numbers may carry the +20 prefix. */
    private static function localPhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone);

        return str_starts_with($digits, '20') && strlen($digits) === 12 ? '0'.substr($digits, 2) : $digits;
    }

    private function auth(PendingRequest $request): PendingRequest
    {
        return $request->withToken($this->setting('api_token'));
    }
}
