<?php

namespace Deva7mad\LaravelCouriersEg\Carriers;

use Carbon\CarbonImmutable;
use Deva7mad\LaravelCouriersEg\Data\BookedShipment;
use Deva7mad\LaravelCouriersEg\Data\ShipmentRequest;
use Deva7mad\LaravelCouriersEg\Data\ShippingLabel;
use Deva7mad\LaravelCouriersEg\Data\TrackingUpdate;
use Deva7mad\LaravelCouriersEg\Enums\Governorate;
use Deva7mad\LaravelCouriersEg\Enums\TrackingStatus;
use Deva7mad\LaravelCouriersEg\Exceptions\CarrierException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Fincart (fincart.io), an aggregator: one API books 25+ couriers and Fincart picks the courier itself
 * (`instaShip`), so the courier it chose comes back on the booking. Built from Fincart's API docs
 * (https://fincart.gitbook.io/fincart-api, read in full on 2026-12-07).
 *
 * Auth: the merchant portal's access token (profile → Access Token) as the bare `Authorization` value.
 * Hosts: production https://api.fincart.io; the docs show https://api.dev.fincart.io for some calls, used
 * here as the sandbox. Pricing: the docs document no pricing endpoint, so quote() is the rate card (if any).
 *
 * Address: Fincart wants its own city and area names (GET /merchant/config/gov: governorates with their
 * areas, English and Arabic, cached a day). Our governorate is matched to Fincart's by name (either
 * language), and the town the shopper typed to one of its areas (the whole name, else the part after
 * "District - "); unmatched, the area named after the governorate stands in, else the booking is refused
 * rather than sent to a guessed area.
 *
 * Pickup: every order names the merchant's `pickupLocationId` (`returnLocationId` on a return): the
 * `pickup_location_id` setting, else the default location from GET /merchant/locations (cached a day).
 * Fragile: no flag in the docs, so the waybill note leads the `description` and the `shippingNotes`.
 * Declared value / insurance / weight: no create field in the docs, so nothing is sent.
 * Allow-open: `openPackageAllowed`, which the docs say needs `images` (the products' photos).
 *
 * Booking: a 201 can still hold the order back for review in Fincart's Action Center (`orderSubStatus`
 * "duplicate" or "missing tracking", with no courier yet). It is booked all the same; the courier's
 * tracking number (`externalId`) is ours when there is one, else Fincart's `orderCode`, and tracking
 * shows the hold as on_hold.
 *
 * TODO(fincart): `courierID` appears only in the bulk-create example and no endpoint lists couriers or
 *                their ids: a request's `courier` is sent only when it is already a Fincart courier id.
 * TODO(fincart): the areas list gives `name_en` and `label_en` (they differ: "15 May - 15-May" / "15 May");
 *                the create examples don't say which one `area` takes. `name_en` is sent: confirm with Fincart.
 * TODO(fincart): the docs' `Authorization` is the bare token everywhere except the set-default-location page
 *                ("<publicKey>:<signature>:<nonce>"); the bare token is used here.
 */
class FincartProvider extends CarrierProvider
{
    public function createShipment(ShipmentRequest $request): BookedShipment
    {
        return $this->book($request, false, 'create');
    }

    /** `orderType: return`: the courier collects the parcel from the shopper and brings it to `returnLocationId`, no cash. */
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
        [$city, $area] = $this->place($request) ?? throw CarrierException::refused("fincart {$operation}: no Fincart area matches the shopper's town in governorate '{$request->governorate}'");
        $cod = $returning ? 0 : $request->cashOnDelivery->minor;
        $allowOpen = $request->allowOpen && ! $returning;
        $body = array_filter([
            'instaShip' => true,
            'source' => 's2s',
            'orderType' => $returning ? 'return' : 'delivery',
            'courierID' => self::courierId($request->courier),
            'customerDetails' => array_filter([
                'name' => $request->receiverName,
                'phone' => self::localPhone($request->receiverPhone),
                'address' => [
                    'addressLine' => collect([$request->addressLine, $request->building, $request->floor, $request->apartment, $request->locality])->filter()->join(', '),
                    'city' => $city,
                    'area' => $area,
                ],
                'shippingNotes' => self::noted($request->waybillNote, $allowOpen ? BostaProvider::ALLOW_OPEN_NOTE : '', ' / '),
                'backupPhone' => $request->receiverSecondPhone ? self::localPhone($request->receiverSecondPhone) : null,
            ], fn ($v) => $v !== null),
            'orderDetails' => array_filter([
                'paymentType' => $returning ? 'without_cash_refund' : ($cod > 0 ? 'with_cash_collection' : 'without_cash_collection'),
                $returning ? 'returnLocationId' : 'pickupLocationId' => $this->pickupLocationId(),
                'packageType' => 'parcel',
                'amount' => $cod > 0 ? round($cod / 100, 2) : 0,
                'noOfItems' => max(1, $request->pieces),
                'description' => self::noted($request->waybillNote, $request->description),
                'openPackageAllowed' => $allowOpen,
                'images' => $allowOpen && $request->photoUrls !== [] ? array_values($request->photoUrls) : null,
                'referenceNumber' => $request->reference,
                'serviceType' => $this->optional('service_type') ?? 'standard',
            ], fn ($v) => $v !== null),
        ], fn ($v) => $v !== null);

        $response = $this->http->send($this->carrier, $operation, 'POST', $this->url('v4/orders/create'), $this->auth(...), $body);
        $id = $response->json('data.orderId');
        if ($response->failed() || ! $id) {
            throw $this->refused($response, $operation, $this->errors($response));
        }

        return new BookedShipment((string) $id, (string) ($response->json('data.externalId') ?: $response->json('data.orderCode') ?: $request->reference));
    }

    /** POST /v4/orders/awb: a PDF, for pending orders only. `label_type` picks paper (A5, Fincart's default), a6 or thermal. */
    public function getLabel(string $trackingNumber, ?string $externalId): ShippingLabel
    {
        $filters = array_filter(['ids' => [$this->orderId($externalId, 'label')], 'type' => $this->optional('label_type')]);
        $response = $this->http->send($this->carrier, 'label', 'POST', $this->url('v4/orders/awb'), $this->auth(...), ['filters' => $filters]);
        if ($response->failed() || ! str_starts_with($response->body(), '%PDF')) {
            throw $this->refused($response, 'label', $this->errors($response));
        }

        return new ShippingLabel($response->body());
    }

    /** GET /v4/orders/external/{id}: the order's `status` and `subStatus`; a failed attempt's reason is the note. */
    public function track(string $trackingNumber, ?string $externalId): TrackingUpdate
    {
        $response = $this->http->send($this->carrier, 'track', 'GET', $this->url('v4/orders/external/'.rawurlencode($this->orderId($externalId, 'track'))), $this->auth(...));
        if ($response->failed() || ! is_array($response->json('data'))) {
            throw $this->refused($response, 'track', $this->errors($response));
        }
        $code = self::statusCode($response->json('data.status'), $response->json('data.subStatus'));
        $reason = $response->json('data.rejectionReason');
        $note = is_string($reason) && $reason !== '' ? mb_substr($reason, 0, 200) : null;

        return new TrackingUpdate($trackingNumber, $code, self::mapStatus($code, $note), null, null, $note);
    }

    /** POST /v4/orders/cancel: only while the order is pending at Fincart. */
    public function cancel(string $trackingNumber, ?string $externalId): void
    {
        $response = $this->http->send($this->carrier, 'cancel', 'POST', $this->url('v4/orders/cancel'), $this->auth(...), ['filters' => ['ids' => [$this->orderId($externalId, 'cancel')]]]);
        $status = $response->json('data.status');
        if ($response->failed() || ($status !== null && $status !== 'success')) {
            throw $this->refused($response, 'cancel', $this->errors($response));
        }
    }

    /**
     * Fincart signs nothing (setup-your-webhooks): it sends the Secret Token set on the dashboard's Webhook
     * Details as the bare `Authorization` header. No secret configured means every call is refused; set
     * the same token on the secondary destination if you use one.
     */
    public function verifyWebhook(Request $request): bool
    {
        $secret = $this->optional('webhook_secret');

        return $secret !== null && hash_equals($secret, (string) $request->header('Authorization'));
    }

    /**
     * One status per call (choose POST on the dashboard: a GET destination gets no body and nothing is read).
     * The parcel is the courier's `trackingNumber`, else Fincart's `orderNumber` (what a booking without a
     * courier yet kept as ours). No event id: the order, its status and `statusUpdatedDate` (epoch ms) identify one change.
     */
    public function parseWebhook(Request $request): array
    {
        $tracking = (string) ($request->input('trackingNumber') ?: $request->input('orderNumber'));
        $status = (string) $request->input('status');
        if ($tracking === '' || $status === '') {
            return [];
        }
        $code = self::statusCode($status, $request->input('subStatus'));
        $updated = $request->input('statusUpdatedDate');
        $note = collect([$request->input('rejectionReason'), $request->input('supportNote')])->filter(fn ($v) => is_string($v) && $v !== '')->join(' — ');
        $note = $note !== '' ? mb_substr($note, 0, 200) : null;

        return [new TrackingUpdate(
            $tracking, $code, self::mapStatus($code, $note),
            is_numeric($updated) ? CarbonImmutable::createFromTimestampMs((int) $updated) : null,
            implode(':', [$request->input('orderId') ?: $tracking, $code, $updated ?? '']),
            $note,
        )];
    }

    /**
     * `status:subStatus`, every pair the docs list (setup-your-webhooks, get-order-logs) for delivery, return and
     * exchange orders. A failed attempt's reason (no answer, reschedule, rejected, out of zone, action required,
     * to be returned) comes separately as `rejectionReason` and is the update's note.
     */
    public static function statusMap(): array
    {
        return [
            'pending:new' => TrackingStatus::Created,
            'pending:ready' => TrackingStatus::Created,                     // a return, waiting for the courier
            'pending:duplicate' => TrackingStatus::OnHold,                  // held in Fincart's Action Center
            'pending:missing area' => TrackingStatus::OnHold,
            'pending:missing tracking' => TrackingStatus::OnHold,
            'processing:picked up' => TrackingStatus::PickedUp,
            'processing:at courier hub' => TrackingStatus::InTransit,
            'processing:out for delivery' => TrackingStatus::OutForDelivery,
            'processing:out for exchange' => TrackingStatus::OutForDelivery,
            'processing:out for return' => TrackingStatus::Returning,       // on the way to collect from the shopper
            'processing:failed attempt' => TrackingStatus::DeliveryFailed,
            'processing:returned to courier' => TrackingStatus::Returning,  // a return, collected from the shopper
            'processing:exchanged & returned to courier' => TrackingStatus::Returning,
            'successful:delivered to customer' => TrackingStatus::Delivered,
            'successful:returned to merchant' => TrackingStatus::Returned,
            'successful:exchanged & returned to merchant' => TrackingStatus::Returned,
            'unsuccessful:delivery failed & returned to merchant' => TrackingStatus::Returned,
            'unsuccessful:delivery failed & returned to merchants' => TrackingStatus::Returned, // get-order-logs' spelling
            'unsuccessful:exchange failed & returned to merchant' => TrackingStatus::Returned,
            'unsuccessful:return failed' => TrackingStatus::DeliveryFailed,
            'unsuccessful:problematic' => TrackingStatus::OnHold,
            'cancelled:cancelled' => TrackingStatus::Cancelled,
        ];
    }

    /** "Processing" + "At Courier Hub" (the order) and "processing" + "at courier hub" (the webhook) are one code. */
    private static function statusCode(mixed $status, mixed $subStatus): string
    {
        $clean = fn (mixed $v) => (string) preg_replace('/\s+/', ' ', mb_strtolower(trim((string) $v)));

        return $clean($status).':'.$clean($subStatus);
    }

    /**
     * Fincart's city and area names for the parcel: the governorate by name, then the shopper's town (or area)
     * among its areas, else the area named after the governorate. Null when either is missing.
     *
     * @return array{0: string, 1: string}|null
     */
    private function place(ShipmentRequest $request): ?array
    {
        $governorate = Governorate::tryFrom((string) $request->governorate);
        if ($governorate === null) {
            return null;
        }
        $names = array_map(fn (string $n) => self::plainPlaceName($n), [$governorate->label('en'), $governorate->label('ar')]);
        $city = collect($this->governorates())->first(fn (array $g) => array_intersect($names, [self::plainPlaceName((string) ($g['name'] ?? '')), self::plainPlaceName((string) ($g['name_ar'] ?? ''))]) !== []);
        if ($city === null) {
            return null;
        }
        $areas = array_values(array_filter((array) ($city['areas'] ?? []), fn ($a) => is_array($a) && isset($a['name_en'])));
        foreach (array_filter([$request->locality, $request->area, $governorate->label('ar'), $governorate->label('en')]) as $typed) {
            if ($area = self::matchArea($areas, $typed)) {
                return [(string) $city['name'], $area];
            }
        }

        return null;
    }

    /**
     * The area a typed town names: the same name as an area or its label (English or Arabic, spelling evened
     * out), else the same as the part after the dash ("Bab ElLouq" is "Abdeen - Bab ElLouq"). Never a partial match.
     *
     * @param  list<array<string, mixed>>  $areas
     */
    private static function matchArea(array $areas, string $typed): ?string
    {
        $needle = self::plainPlaceName($typed);
        if ($needle === '') {
            return null;
        }
        $whole = fn (array $a) => array_map(fn (string $k) => self::plainPlaceName((string) ($a[$k] ?? '')), ['name_en', 'name_ar', 'label_en', 'label_ar']);
        $part = fn (array $a) => array_map(fn (string $k) => self::plainPlaceName((string) last(explode(' - ', (string) ($a[$k] ?? '')))), ['name_en', 'name_ar']);
        foreach ([$whole, $part] as $names) {
            foreach ($areas as $a) {
                if (in_array($needle, $names($a), true)) {
                    return (string) $a['name_en'];
                }
            }
        }

        return null;
    }

    /**
     * Fincart's governorates with their areas (GET /merchant/config/gov, cached a day). A failed or empty answer isn't kept.
     *
     * @return list<array<string, mixed>>
     */
    private function governorates(): array
    {
        $key = 'fincart:governorates:'.md5($this->setting('base_url'));
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }
        $response = $this->http->send($this->carrier, 'areas', 'GET', $this->url('merchant/config/gov'), $this->auth(...));
        $list = $response->successful() ? array_values(array_filter((array) $response->json('body.governorates'), fn ($g) => is_array($g) && isset($g['name']))) : [];
        if ($list !== []) {
            Cache::put($key, $list, now()->addDay());
        }

        return $list;
    }

    /** The `pickup_location_id` setting, else the merchant's default pickup location (GET /merchant/locations, cached a day). */
    private function pickupLocationId(): string
    {
        $set = $this->optional('pickup_location_id');
        if ($set !== null) {
            return $set;
        }
        $key = 'fincart:pickup-location:'.md5($this->setting('base_url').$this->setting('api_token'));
        $cached = Cache::get($key);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        $response = $this->http->send($this->carrier, 'pickup_locations', 'GET', $this->url('merchant/locations'), $this->auth(...));
        $locations = $response->successful() ? array_values(array_filter((array) $response->json('body'), fn ($l) => is_array($l) && isset($l['_id']))) : [];
        $default = collect($locations)->first(fn (array $l) => ($l['is_default'] ?? false) === true) ?? ($locations[0] ?? null);
        if ($default === null) {
            throw CarrierException::refused('fincart pickup: no pickup location (Fincart portal → pickup locations)');
        }
        Cache::put($key, (string) $default['_id'], now()->addDay());

        return (string) $default['_id'];
    }

    /** A Fincart courier id (a 24-hex ObjectId, as in the bulk-create example's `courierID`), else nothing: Fincart chooses. */
    private static function courierId(?string $courier): ?string
    {
        return $courier !== null && preg_match('/^[a-f0-9]{24}$/i', $courier) ? $courier : null;
    }

    private function orderId(?string $externalId, string $operation): string
    {
        return $externalId ?: throw CarrierException::refused("fincart {$operation}: needs the Fincart order id");
    }

    /** Fincart's reasons for a refusal (`errors`: ["Invalid Phone"]), which say more than its `message` ("Bad Request Exception"). */
    private function errors(Response $response): ?string
    {
        $errors = $response->json('errors');
        $joined = is_array($errors) ? collect($errors)->flatten()->filter(fn ($v) => is_string($v) && $v !== '')->join(' ') : '';

        return $joined !== '' ? $joined : null;
    }

    /** Fincart's examples use the local 11-digit form (0100000XXXX); our numbers may carry the +20 prefix. */
    private static function localPhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone);

        return str_starts_with($digits, '20') && strlen($digits) === 12 ? '0'.substr($digits, 2) : $digits;
    }

    private function auth(PendingRequest $request): PendingRequest
    {
        return $request->withHeaders(['Authorization' => $this->setting('api_token')]);
    }
}
