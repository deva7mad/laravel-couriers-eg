<?php

namespace Deva7mad\LaravelCouriersEg\Carriers;

use Carbon\CarbonImmutable;
use Deva7mad\LaravelCouriersEg\Contracts\ListsAreas;
use Deva7mad\LaravelCouriersEg\Contracts\ListsPickupLocations;
use Deva7mad\LaravelCouriersEg\Contracts\SchedulesPickups;
use Deva7mad\LaravelCouriersEg\Contracts\TracksHistory;
use Deva7mad\LaravelCouriersEg\Data\Area;
use Deva7mad\LaravelCouriersEg\Data\BookedShipment;
use Deva7mad\LaravelCouriersEg\Data\PickupLocation;
use Deva7mad\LaravelCouriersEg\Data\PickupRequest;
use Deva7mad\LaravelCouriersEg\Data\PickupState;
use Deva7mad\LaravelCouriersEg\Data\ShipmentRequest;
use Deva7mad\LaravelCouriersEg\Data\ShippingLabel;
use Deva7mad\LaravelCouriersEg\Data\TrackingUpdate;
use Deva7mad\LaravelCouriersEg\Enums\PickupStatus;
use Deva7mad\LaravelCouriersEg\Enums\TrackingStatus;
use Deva7mad\LaravelCouriersEg\Exceptions\CarrierException;
use Deva7mad\LaravelCouriersEg\Money;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Bosta, from its official OpenAPI spec (https://docs.bosta.co/api/api.yaml, v2.0.0) and how-to pages
 * (docs.bosta.co/docs/how-to/…). Auth: the API key itself in `Authorization` (Dashboard → Settings →
 * API Integration; cancelling needs a Full Access key).
 *
 * Fragile: Bosta has no fragile flag on a delivery (`hasFragileItems` exists only on pickup requests),
 * so the fragile note travels in `notes` and the package description. Insurance is a business-level
 * plan at Bosta; per parcel we send the declared value in `goodsInfo.amount`, without which "the
 * insurance will not be calculated" (create-your-first-delivery).
 *
 * Sandbox: Bosta staging (stg-app.bosta.co, from Bosta's own PHP SDK). Whether a production key works
 * there isn't documented: ask Bosta (help@bosta.co) for a staging key.
 * Allow-open-on-delivery (a fee in our contract): sent as `allowToOpenPackage` (CreateDelivery, spec v2.0.0), which
 * Bosta accepts only with `deliveryImages` (an ALLOW_TO_OPEN_THE_PACKAGE entry of 1–10 photo URLs): the products'
 * photos. The instruction also stays in `notes` for the courier.
 * TODO(bosta): the JSON key holding the mass-AWB base64 PDF isn't in the spec; getLabel() reads `data`
 *              and checks it decodes to a PDF — confirm against a real response.
 *
 * Address: Bosta wants a district on every drop-off (`districtId`, or `districtName` with `cityId`:
 * AddressCreateDelivery). Our governorate maps to Bosta's city by its code (GET /cities, EG-01…EG-28),
 * and the town the shopper typed is matched to that city's districts (GET /cities/{cityId}/districts,
 * Arabic or English, cached a day); unmatched, it goes as `districtName` with the `cityId`.
 */
class BostaProvider extends CarrierProvider implements ListsAreas, ListsPickupLocations, SchedulesPickups, TracksHistory
{
    /** A pickup request's `state` (GET /pickups/{id}) that still means a visit to come; anything else in PICKUP_DONE or PICKUP_OFF ends it. */
    private const PICKUP_DONE = ['Picked up', 'Picked Up', 'Received at warehouse'];

    private const PICKUP_OFF = ['Canceled', 'Cancelled', 'Exception', 'Failed'];

    /** `type` 10 = Deliver (CD) */
    private const TYPE_DELIVER = 10;

    /** `type` 25 = CRP, customer return pickup (CD) */
    private const TYPE_RETURN_PICKUP = 25;

    /** Our governorate → Bosta's city `code` (GET /cities). */
    private const CITY_CODES = [
        'cairo' => 'EG-01', 'alexandria' => 'EG-02', 'beheira' => 'EG-04', 'dakahlia' => 'EG-05', 'qalyubia' => 'EG-06',
        'gharbia' => 'EG-07', 'kafr_el_sheikh' => 'EG-08', 'monufia' => 'EG-09', 'sharqia' => 'EG-10', 'ismailia' => 'EG-11',
        'suez' => 'EG-12', 'port_said' => 'EG-13', 'damietta' => 'EG-14', 'faiyum' => 'EG-15', 'beni_suef' => 'EG-16',
        'asyut' => 'EG-17', 'sohag' => 'EG-18', 'minya' => 'EG-19', 'qena' => 'EG-20', 'aswan' => 'EG-21', 'luxor' => 'EG-22',
        'red_sea' => 'EG-23', 'new_valley' => 'EG-24', 'giza' => 'EG-25', 'south_sinai' => 'EG-26', 'north_sinai' => 'EG-27',
        'matrouh' => 'EG-28',
    ];

    /** For the courier, when the shopper may open the parcel before accepting it. */
    public const ALLOW_OPEN_NOTE = 'ALLOWED TO OPEN BEFORE ACCEPTING - يسمح بفتح الشحنة قبل الاستلام';

    public function createShipment(ShipmentRequest $request): BookedShipment
    {
        return $this->book($request, self::TYPE_DELIVER, 'create');
    }

    /**
     * A customer return pickup (CRP, `type` 25): the courier collects the returned parcel from the
     * shopper and brings it back. No money changes hands at the door (`cod` 0: refund the shopper
     * yourself); the waybill note goes in `returnNotes`, the field Bosta names for Exchange/CRP.
     *
     * TODO(bosta): confirm in sandbox that a CRP takes the shopper's address in `dropOffAddress` (the
     *              spec shares one schema for all types) and returns to `businessLocationId` / `returnAddress`.
     */
    public function createReturnPickup(ShipmentRequest $request): BookedShipment
    {
        return $this->book($request, self::TYPE_RETURN_PICKUP, 'create_return');
    }

    public static function booksReturnPickups(): bool
    {
        return true;
    }

    private function book(ShipmentRequest $request, int $type, string $operation): BookedShipment
    {
        [$first, $last] = array_pad(explode(' ', trim($request->receiverName), 2), 2, null);
        $returning = $type === self::TYPE_RETURN_PICKUP;
        $body = array_filter([
            'type' => $type,
            'cod' => $returning ? 0 : $this->major($request->cashOnDelivery),
            'specs' => ['packageType' => 'Parcel', 'packageDetails' => ['itemsCount' => $request->pieces, 'description' => mb_substr(self::noted($request->waybillNote, $request->description), 0, 500)]],
            'dropOffAddress' => array_filter([
                'firstLine' => $request->addressLine,
                'secondLine' => $request->area,
                'city' => $request->city,
                ...$this->district($request),
                'buildingNumber' => $request->building,
                'floor' => $request->floor,
                'apartment' => $request->apartment,
            ], fn ($v) => $v !== null && $v !== ''),
            'receiver' => array_filter(['firstName' => $first, 'lastName' => $last, 'phone' => $request->receiverPhone, 'secondPhone' => $request->receiverSecondPhone]),
            'notes' => self::noted($request->waybillNote, $request->allowOpen ? self::ALLOW_OPEN_NOTE : '', ' / '),
            'returnNotes' => $returning && $request->waybillNote !== '' ? $request->waybillNote : null,
            'businessReference' => $request->reference,
            'goodsInfo' => ['amount' => $this->major($request->declaredValue)],
            // printed on the AWB as "Open package"; Bosta refuses it without 1–10 photos of what is inside (errorCode 2150)
            'allowToOpenPackage' => $request->allowOpen && ! $returning ? true : null,
            'deliveryImages' => $request->allowOpen && ! $returning && $request->photoUrls !== []
                ? [['type' => 'ALLOW_TO_OPEN_THE_PACKAGE', 'images' => array_slice($request->photoUrls, 0, 10)]]
                : null,
            'businessLocationId' => $request->pickupLocationId ?? $this->optional('business_location_id'),
        ], fn ($v) => $v !== null);

        $response = $this->http->send($this->carrier, $operation, 'POST', $this->url('deliveries?apiVersion=1'), $this->auth(...), $body);
        if ($response->failed() || $response->json('success') === false || ! $response->json('data.trackingNumber')) {
            throw $this->refused($response, $operation);
        }

        return new BookedShipment((string) $response->json('data._id'), (string) $response->json('data.trackingNumber'));
    }

    public function getLabel(string $trackingNumber, ?string $externalId): ShippingLabel
    {
        $response = $this->http->send($this->carrier, 'label', 'POST', $this->url('deliveries/mass-awb'), $this->auth(...), [
            'trackingNumbers' => $trackingNumber, 'requestedAwbType' => 'A6', 'lang' => 'en',
        ]);
        if ($response->failed()) {
            throw $this->refused($response, 'label');
        }
        $pdf = is_string($encoded = $response->json('data')) ? base64_decode($encoded, true) : false;
        if ($pdf === false || ! str_starts_with($pdf, '%PDF')) {
            throw CarrierException::refused('bosta label: response did not carry a base64 PDF in `data` (see BostaProvider TODO)');
        }

        return new ShippingLabel($pdf);
    }

    public function track(string $trackingNumber, ?string $externalId): TrackingUpdate
    {
        $response = $this->http->send($this->carrier, 'track', 'GET', $this->url('deliveries/business/'.rawurlencode($trackingNumber)), $this->auth(...));
        if ($response->failed()) {
            throw $this->refused($response, 'track');
        }
        $code = $response->json('data.state.code') ?? $response->json('state.code');
        // documented on the delivery (example 63.949); whether it holds VAT, COD and opening fees, or is final, it does not say
        $fees = $response->json('data.shipmentFees') ?? $response->json('shipmentFees');

        return new TrackingUpdate($trackingNumber, (string) $code, self::mapStatus($code),
            cost: is_numeric($fees) ? Money::fromDecimal((string) round((float) $fees, 2), 'EGP') : null);
    }

    /** Bosta's districts in one of our governorates (GET /cities, then /cities/{id}/districts), each bookable by `districtId`. */
    public function areas(string $governorate): array
    {
        $cityId = $this->cityId($governorate);
        if ($cityId === null) {
            return [];
        }

        return array_map(fn (array $d) => new Area(
            (string) $d['districtId'],
            (string) ($d['districtName'] ?? $d['districtOtherName'] ?? ''),
            isset($d['districtOtherName']) ? (string) $d['districtOtherName'] : null,
            isset($d['zoneName']) ? (string) $d['zoneName'] : null,
            ['districtId' => (string) $d['districtId']],
        ), $this->districts($cityId));
    }

    /**
     * The same GET /deliveries/business/{trackingNumber}, read for the whole route. `log` records every change
     * to the delivery; the ones that move `state_code` are the route, at the time of the change, with the hub
     * when the change names one (`state_receivedAtWarehouse_warehouse`, else the hub that scanned it). Without
     * a log, the done steps of `timeline` (code and date, no hub). The current `state` closes the list when the
     * route doesn't already end on it, so the last entry is always where the parcel is now.
     */
    public function history(string $trackingNumber, ?string $externalId): array
    {
        $response = $this->http->send($this->carrier, 'track', 'GET', $this->url('deliveries/business/'.rawurlencode($trackingNumber)), $this->auth(...));
        if ($response->failed()) {
            throw $this->refused($response, 'track');
        }
        $data = (array) ($response->json('data') ?? $response->json());
        $route = [];
        foreach ((array) ($data['log'] ?? []) as $entry) {
            $actions = is_array($entry) && is_array($entry['actionsList'] ?? null) ? $entry['actionsList'] : [];
            $code = $actions['state_code']['after'] ?? null;
            if (is_int($code) || is_string($code)) {
                $route[] = $this->routeStep($trackingNumber, (string) $code, $entry['time'] ?? null, self::hubIn($actions));
            }
        }
        if ($route === []) {
            foreach ((array) ($data['timeline'] ?? []) as $step) {
                if (is_array($step) && ($step['done'] ?? false) && isset($step['code'], $step['date'])) {
                    $route[] = $this->routeStep($trackingNumber, (string) $step['code'], $step['date'], null);
                }
            }
        }
        $current = $data['state']['code'] ?? null;
        $last = $route === [] ? null : $route[array_key_last($route)];
        if ((is_int($current) || is_string($current)) && $last?->carrierStatus !== (string) $current) {
            $warehouse = $data['state']['receivedAtWarehouse'] ?? null;
            $route[] = $this->routeStep($trackingNumber, (string) $current, null, is_array($warehouse) ? self::hubName($warehouse['warehouse'] ?? null) : null);
        }
        // where the parcel is now carries what Bosta charges for it so far, as track() does
        $fees = $data['shipmentFees'] ?? null;
        if ($route !== [] && is_numeric($fees)) {
            $now = array_pop($route);
            $route[] = new TrackingUpdate($now->trackingNumber, $now->carrierStatus, $now->status, $now->occurredAt, $now->eventKey, $now->note, $now->location,
                Money::fromDecimal((string) round((float) $fees, 2), 'EGP'));
        }

        return $route;
    }

    private function routeStep(string $trackingNumber, string $code, mixed $time, ?string $hub): TrackingUpdate
    {
        try {
            $at = is_string($time) && $time !== '' ? CarbonImmutable::parse($time) : null;
        } catch (\Throwable) {
            $at = null;
        }

        return new TrackingUpdate($trackingNumber, $code, self::mapStatus($code), $at, implode(':', [$trackingNumber, $code, $at?->getTimestampMs() ?? '']), null, $hub);
    }

    /**
     * The hub a log entry names: where the parcel was received, else the hub that scanned it.
     *
     * @param  array<string, mixed>  $actions  the entry's `actionsList`
     */
    private static function hubIn(array $actions): ?string
    {
        return self::hubName($actions['state_receivedAtWarehouse_warehouse']['after'] ?? null)
            ?? self::hubName($actions['lastScannedHub']['after'] ?? null);
    }

    private static function hubName(mixed $hub): ?string
    {
        $name = is_array($hub) ? ($hub['name'] ?? $hub['nameAr'] ?? null) : null;

        return is_string($name) && trim($name) !== '' ? mb_substr(trim($name), 0, 120) : null;
    }

    public function cancel(string $trackingNumber, ?string $externalId): void
    {
        $response = $this->http->send($this->carrier, 'cancel', 'DELETE', $this->url('deliveries/business/'.rawurlencode($trackingNumber).'/terminate'), $this->auth(...));
        if ($response->failed() || $response->json('success') === false) {
            throw $this->refused($response, 'cancel');
        }
    }

    /**
     * Bosta signs nothing (get-delivery-status-via-webhook): it sends back the Authorization value we
     * set on the dashboard's webhook. No secret configured means every call is refused.
     */
    public function verifyWebhook(Request $request): bool
    {
        $secret = $this->optional('webhook_secret');

        return $secret !== null && hash_equals($secret, (string) $request->header('Authorization'));
    }

    /**
     * Fired on status changes only (not on creation). There is no event id: the key is the delivery,
     * its state and Bosta's `timeStamp` (epoch ms), which together identify one change.
     */
    public function parseWebhook(Request $request): array
    {
        $tracking = (string) $request->input('trackingNumber');
        $state = (string) $request->input('state');
        if ($tracking === '' || $state === '') {
            return [];
        }
        $at = is_numeric($ms = $request->input('timeStamp')) ? CarbonImmutable::createFromTimestampMs((int) $ms) : null;

        return [new TrackingUpdate(
            $tracking, $state, self::mapStatus($state), $at,
            implode(':', [$request->input('_id') ?: $tracking, $state, $request->input('timeStamp') ?? '']),
            $request->input('exceptionReason') ? mb_substr((string) $request->input('exceptionReason'), 0, 200) : null,
        )];
    }

    /** Bosta's `state` codes, as listed in get-delivery-status-via-webhook. */
    public static function statusMap(): array
    {
        return [
            '10' => TrackingStatus::Created,        // Pickup requested (New)
            '11' => TrackingStatus::Created,        // Waiting for route
            '20' => TrackingStatus::Created,        // Route assigned
            '21' => TrackingStatus::PickedUp,       // Picked up from business
            '22' => TrackingStatus::Returning,      // Picking up from consignee (return / exchange leg)
            '23' => TrackingStatus::Returning,      // Picked up from consignee
            '24' => TrackingStatus::InTransit,      // Received at warehouse
            '25' => TrackingStatus::InTransit,      // Fulfilled
            '30' => TrackingStatus::InTransit,      // In transit between hubs
            '40' => TrackingStatus::Unknown,        // Picking up (cash collection orders only: never ours)
            '41' => TrackingStatus::OutForDelivery, // Picked up (out for delivery / out for return)
            '45' => TrackingStatus::Delivered,
            '46' => TrackingStatus::Returned,       // Returned to business
            '47' => TrackingStatus::DeliveryFailed, // Exception (exceptionCode says why)
            '48' => TrackingStatus::Cancelled,      // Terminated
            '49' => TrackingStatus::Cancelled,      // Canceled
            '60' => TrackingStatus::Returned,       // Returned to stock
            '100' => TrackingStatus::Lost,
            '101' => TrackingStatus::Damaged,
            '102' => TrackingStatus::OnHold,        // Investigation
            '103' => TrackingStatus::OnHold,        // Awaiting your action
            '104' => TrackingStatus::Unknown,       // Archived
            '105' => TrackingStatus::OnHold,        // On hold
        ];
    }

    /**
     * The district part of a drop-off address: Bosta's `districtId` when the shopper's town (or area)
     * matches one of the city's districts, else their town as `districtName` with the `cityId`. Nothing
     * when the governorate has no Bosta city (Bosta then answers with its own reason).
     *
     * @return array{districtId?: string, districtName?: string, cityId?: string}
     */
    private function district(ShipmentRequest $request): array
    {
        if (isset($request->destination['districtId'])) {
            return ['districtId' => (string) $request->destination['districtId']];
        }
        $cityId = $this->cityId($request->governorate);
        if ($cityId === null) {
            return [];
        }
        $districts = $this->districts($cityId);
        foreach (array_filter([$request->locality, $request->area]) as $typed) {
            if ($districtId = self::matchDistrict($districts, $typed)) {
                return ['districtId' => $districtId];
            }
        }

        return ['districtName' => $request->locality ?: ($request->area ?: $request->city), 'cityId' => $cityId];
    }

    /** Bosta's id for our governorate, by its city code (GET /cities, cached a day). */
    private function cityId(?string $governorate): ?string
    {
        $code = self::CITY_CODES[$governorate] ?? null;
        if ($code === null) {
            return null;
        }
        $cities = $this->lookup('bosta:cities:'.md5($this->setting('base_url')), 'cities', 'cities', fn (array $json) => is_array($json['data']['list'] ?? null) ? array_column($json['data']['list'], '_id', 'code') : null);

        return $cities[$code] ?? null;
    }

    /**
     * A reference list from Bosta, kept a day. A failed or odd answer isn't kept and reads as empty:
     * the booking then goes without the district and Bosta says what it misses.
     *
     * @param  callable(array<mixed>): ?array<mixed>  $read
     * @return array<mixed>
     */
    private function lookup(string $key, string $operation, string $path, callable $read): array
    {
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }
        $response = $this->http->send($this->carrier, $operation, 'GET', $this->url($path), $this->auth(...));
        $list = $response->successful() && is_array($response->json()) ? $read($response->json()) : null;
        if ($list === null || $list === []) {
            return [];
        }
        Cache::put($key, $list, now()->addDay());

        return $list;
    }

    /**
     * One city's districts (GET /cities/{cityId}/districts, cached a day), those Bosta delivers to.
     *
     * @return list<array<string, mixed>>
     */
    private function districts(string $cityId): array
    {
        return $this->lookup('bosta:districts:'.md5($this->setting('base_url').$cityId), 'districts', "cities/{$cityId}/districts", fn (array $json) => is_array($json['data'] ?? null)
            ? array_values(array_filter($json['data'], fn ($d) => is_array($d) && ($d['dropOffAvailability'] ?? true) !== false && isset($d['districtId'])))
            : null);
    }

    /**
     * The district a typed town names: the same name as a district (Arabic or English, spelling evened
     * out, Bosta's bracketed aside ignored: "النزهة الجديدة" is "النزهه الجديده (جوزيف تيتو)"), else
     * as a zone (a district in it). Never a partial match: "Cairo" is not "Cairo Airport".
     *
     * @param  list<array<string, mixed>>  $districts
     */
    private static function matchDistrict(array $districts, string $typed): ?string
    {
        $needle = self::plainPlaceName($typed);
        if ($needle === '') {
            return null;
        }
        foreach ([['districtName', 'districtOtherName'], ['zoneName', 'zoneOtherName']] as $keys) {
            foreach ($districts as $d) {
                if (in_array($needle, array_map(fn ($k) => self::plainPlaceName((string) ($d[$k] ?? '')), $keys), true)) {
                    return (string) $d['districtId'];
                }
            }
        }

        return null;
    }

    // --- the courier's visit to your location (Pickup Requests): one a day collects every parcel booked with Bosta ---------

    /**
     * GET /pickups/available-dates: the days Bosta's courier can come, as "Y-m-d" (verified live 2026-12-07; the
     * spec's example shows "Mon, 25 Oct.", read too). Bosta drops today once its cut-off has passed.
     */
    public function pickupDates(): array
    {
        $response = $this->http->send($this->carrier, 'pickup_dates', 'GET', $this->url('pickups/available-dates?days=5'), $this->auth(...));
        if ($response->failed() || $response->json('success') === false) {
            throw $this->refused($response, 'pickup_dates');
        }

        return array_values(array_filter(array_map(fn ($day) => self::pickupDate($day), (array) $response->json('data'))));
    }

    /** The business's open pickup requests (GET /pickups, newest first), one of them for that day and location; made by us or in Bosta's app. */
    public function findPickup(CarbonImmutable $date, ?string $locationId = null): ?PickupState
    {
        $response = $this->http->send($this->carrier, 'pickups', 'GET', $this->url('pickups?page=1&limit=50&sortBy=-updatedAt'), $this->auth(...));
        if ($response->failed() || $response->json('success') === false) {
            throw $this->refused($response, 'pickups');
        }
        foreach ((array) $response->json('data.list') as $row) {
            $state = is_array($row) ? $this->readPickup($row) : null;
            if (! $state || $state->status !== PickupStatus::Requested || ! $state->date?->isSameDay($date)) {
                continue;
            }
            // a visit to another of our locations doesn't collect here
            $at = $row['businessLocationId'] ?? null;
            if ($at === null || $at === ($locationId ??= $this->businessLocationId())) {
                return $state;
            }
        }

        return null;
    }

    /** POST /pickups: the courier comes to the business location on that day. */
    public function requestPickup(PickupRequest $request): PickupState
    {
        $body = array_filter([
            'businessLocationId' => $request->locationId ?? $this->businessLocationId(),
            'scheduledDate' => $request->date->toDateString(),
            'contactPerson' => array_filter(['name' => $request->contactName, 'phone' => $request->contactPhone]),
            'numberOfParcels' => max(1, $request->parcels),
            'packageType' => 'Normal',
            'hasFragileItems' => $request->fragile,
            'notes' => mb_substr($request->note, 0, 200),
            'trackingNumbers' => $request->trackingNumbers ?: null,
        ], fn ($v) => $v !== null && $v !== '' && $v !== []);
        $response = $this->http->send($this->carrier, 'pickup_create', 'POST', $this->url('pickups'), $this->auth(...), $body);
        $state = is_array($response->json('data')) ? $this->readPickup($response->json('data')) : null;
        if ($response->failed() || $response->json('success') === false || $state === null) {
            throw $this->refused($response, 'pickup_create');
        }

        return $state;
    }

    public function pickupState(string $id): PickupState
    {
        $response = $this->http->send($this->carrier, 'pickup_view', 'GET', $this->url('pickups/'.rawurlencode($id)), $this->auth(...));
        // a pickup called off is deleted, not marked: Bosta then answers 400 "Pickup request with id: … is not found." (verified live 2026-12-07)
        if ($response->status() === 400 && str_contains(strtolower((string) $response->json('message')), 'not found')) {
            return new PickupState($id, PickupStatus::Cancelled, 'Deleted', null);
        }
        $state = is_array($response->json('data')) ? $this->readPickup($response->json('data')) : null;
        if ($response->failed() || $state === null) {
            throw $this->refused($response, 'pickup_view');
        }

        return $state;
    }

    public function cancelPickup(string $id): void
    {
        $response = $this->http->send($this->carrier, 'pickup_cancel', 'DELETE', $this->url('pickups/'.rawurlencode($id)), $this->auth(...));
        if ($response->failed() || $response->json('success') === false) {
            throw $this->refused($response, 'pickup_cancel');
        }
    }

    /** @param  array<string, mixed>  $row  one pickup request as Bosta returns it */
    private function readPickup(array $row): ?PickupState
    {
        $id = (string) ($row['_id'] ?? '');
        if ($id === '') {
            return null;
        }
        $state = (string) ($row['state'] ?? '');
        $status = match (true) {
            in_array($state, self::PICKUP_DONE, true) => PickupStatus::PickedUp,
            in_array($state, self::PICKUP_OFF, true) => PickupStatus::Cancelled,
            default => PickupStatus::Requested, // Requested, Route Assigned, Picking up…: still to come
        };

        return new PickupState($id, $status, $state, self::pickupDate($row['scheduledDate'] ?? null) ?? self::pickupDate($row['initialScheduledDate'] ?? null),
            isset($row['scheduledTimeSlot']) ? (string) $row['scheduledTimeSlot'] : null);
    }

    /**
     * A day as Bosta writes it, read in the shop's time zone: "2026-12-08", "2026-12-08T00:00:00.000Z" (a pickup in
     * full), "12-08-2026, 03:00:00" (the list's month-first form) or "Mon, 25 Oct." (the spec's example, the coming one).
     */
    private static function pickupDate(mixed $value): ?CarbonImmutable
    {
        $text = trim((string) $value);
        $zone = (string) config('couriers-eg.timezone', 'Africa/Cairo');
        try {
            return match (true) {
                (bool) preg_match('/^(\d{4}-\d{2}-\d{2})/', $text, $m) => CarbonImmutable::createFromFormat('!Y-m-d', $m[1], $zone),
                (bool) preg_match('/^(\d{2})-(\d{2})-(\d{4})/', $text, $m) => CarbonImmutable::createFromFormat('!Y-m-d', "{$m[3]}-{$m[1]}-{$m[2]}", $zone),
                (bool) preg_match('/^\w{3}, (\d{1,2}) (\w{3})/', $text, $m) => (function () use ($m, $zone) {
                    $day = CarbonImmutable::createFromFormat('!j M Y', "{$m[1]} {$m[2]} ".now($zone)->year, $zone);

                    return $day->lt(now($zone)->startOfDay()) ? $day->addYear() : $day;
                })(),
                default => null,
            } ?: null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** The business location the courier collects from: `business_location_id` when set, else Bosta's default (GET /pickup-locations, cached a day). */
    private function businessLocationId(): string
    {
        $set = $this->optional('business_location_id');
        if ($set !== null) {
            return $set;
        }
        $locations = $this->knownLocations();
        $default = collect($locations)->first(fn (PickupLocation $l) => $l->default) ?? $locations[0] ?? null;

        return $default->id ?? throw CarrierException::refused('bosta pickup: no business location (Bosta → Settings → Locations)');
    }

    /** The business locations added in Bosta, asked for now: one added a minute ago is there. */
    public function pickupLocations(): array
    {
        Cache::forget($this->locationsKey());

        return $this->knownLocations();
    }

    private function locationsKey(): string
    {
        return 'bosta:pickup-locations:'.md5($this->setting('base_url').$this->setting('api_key'));
    }

    /** @return list<PickupLocation> GET /pickup-locations, cached a day */
    private function knownLocations(): array
    {
        $rows = $this->lookup($this->locationsKey(), 'pickup_locations', 'pickup-locations',
            fn (array $json) => is_array($json['data']['list'] ?? null) ? array_values($json['data']['list']) : null);

        return array_values(array_map(
            fn (array $row) => new PickupLocation((string) $row['_id'], (string) ($row['locationName'] ?? $row['_id']), (bool) ($row['isDefault'] ?? false)),
            array_filter((array) $rows, fn ($row) => is_array($row) && isset($row['_id'])),
        ));
    }

    private function auth(PendingRequest $request): PendingRequest
    {
        return $request->withHeaders(['Authorization' => $this->setting('api_key')]);
    }
}
