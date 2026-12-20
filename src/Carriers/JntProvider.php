<?php

namespace Deva7mad\LaravelCouriersEg\Carriers;

use Carbon\CarbonImmutable;
use Deva7mad\LaravelCouriersEg\Contracts\ReportsCosts;
use Deva7mad\LaravelCouriersEg\Contracts\TracksHistory;
use Deva7mad\LaravelCouriersEg\Data\BookedShipment;
use Deva7mad\LaravelCouriersEg\Data\ShipmentRequest;
use Deva7mad\LaravelCouriersEg\Data\ShippingLabel;
use Deva7mad\LaravelCouriersEg\Data\TrackingUpdate;
use Deva7mad\LaravelCouriersEg\Enums\TrackingStatus;
use Deva7mad\LaravelCouriersEg\Exceptions\CarrierException;
use Deva7mad\LaravelCouriersEg\Money;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;

/**
 * J&T Express Egypt, from its open platform docs (https://open.jtjms-eg.com/#/apiDoc/…): basic
 * (signing), orderserve/create, orderserve/expressquery (print), orderserve/cancel, logistics/query
 * (trace), logistics/statusFeedback (track push).
 *
 * Every call is a form post with one field, `bizContent` (a JSON string), and the headers `apiAccount`,
 * `timestamp` (ms) and `digest` = base64(md5(bizContent . privateKey)). Order calls also carry a
 * business `digest` = base64(md5(customerCode . UPPER(md5(password . "jadada236t2")) . privateKey)).
 *
 * Fragile: J&T has no fragile flag, but its goods types include ITN7 "Fragile Items"; insurance is
 * `offerFee` (insured amount, EGP); the declared value goes on the item (`items[].itemValue`).
 *
 * TODO(jnt): the trace sample sends `scanType` as text ("Delivery scan") while the field table lists
 *            numbers 1–15; statusMap() maps the documented numbers only — confirm what `scanTypeCode` carries.
 * TODO(jnt): webhook verification recomputes the header digest the way requests are signed; the push docs
 *            list the same headers but don't state the check. Confirm with J&T, and how the push URL is registered.
 * TODO(jnt): receiver prov/city/area must match J&T's address list (errors 145003060–62), and J&T's open platform
 *            offers no lookup for it (checked 2026-12-15). Pass J&T's names as ShipmentRequest::$destination; without
 *            them the governorate's name and the shopper's town go as typed.
 * TODO(jnt): error 145003200 asks for a service type of 01 or 02, a field the create docs do not list: ask J&T.
 * Sender: required in full (name, phone, prov, city, area, street) and refused here when incomplete. `network`
 * (setting) is the J&T branch we work with. Collection: sendStartTime/sendEndTime from ShipmentRequest's
 * collectFrom/collectUntil, both or neither. Opening: no documented field, so the instruction leads `remark`.
 * Field limits (create docs): itemName 30, item desc 100, remark 200, mobile/phone 11; text is shortened on a word.
 * Place: every scan names the J&T branch that made it (`scanNetworkName`, "GI-Imbaba BR") and where that branch is,
 * in Arabic (`scanNetworkCity` "إمبابة", `scanNetworkProvince` "الجيزة"); TrackingUpdate::$location is the city and
 * province, else the branch's name. Pushes and the trace send the same scan fields.
 * Cost: create answers `sumFreight` and getWaybillInfo `totalFreight`/`freight`, both J&T's reference amounts.
 * `weight` (kg) is the parcel's (ShipmentRequest::weightGrams); the `default_weight` setting stands in when there is none.
 * Without J&T API access, set `by_hand` and the manager builds ManualProvider instead (quotes still work).
 */
class JntProvider extends CarrierProvider implements ReportsCosts, TracksHistory
{
    private const PASSWORD_SALT = 'jadada236t2';

    /** goodsType / itemType ITN7 = "Fragile Items" */
    private const FRAGILE_GOODS = 'ITN7';

    public function createShipment(ShipmentRequest $request): BookedShipment
    {
        $sender = $this->sender($request);
        $town = $request->locality ?: ($request->area ?: $request->city);
        $receiver = array_filter([
            'name' => self::shorten($request->receiverName, 50),
            'mobile' => self::localPhone($request->receiverPhone),
            'phone' => self::localPhone($request->receiverSecondPhone ?? $request->receiverPhone),
            'countryCode' => 'EGY',
            // J&T's own place names when they were resolved before booking; else the governorate and the town as typed
            'prov' => $request->destination['prov'] ?? $request->city,
            'city' => $request->destination['city'] ?? $town,
            'area' => $request->destination['area'] ?? $town,
            'street' => self::shorten($request->addressLine, 200),
            'building' => $request->building ? self::shorten($request->building, 20) : null,
            'floor' => $request->floor ? self::shorten($request->floor, 20) : null,
            'flats' => $request->apartment ? self::shorten($request->apartment, 20) : null,
            'longitude' => $request->longitude,
            'latitude' => $request->latitude,
        ], fn ($v) => $v !== null && $v !== '');

        $response = $this->call('create', 'order/addOrder', [
            ...$this->business(),
            // the J&T branch we work with, when J&T gave us its code
            'network' => $this->optional('network'),
            'txlogisticId' => $request->reference,
            // required ("Pay type error" without it). PP_PM: the merchant settles freight monthly with J&T (setting `pay_type`)
            'payType' => $this->optional('pay_type') ?? 'PP_PM',
            'expressType' => 'EZ',
            'deliveryType' => '04',
            'operateType' => 1,
            // when the courier may come to collect; J&T refuses one without the other (145003088)
            ...$this->collectionWindow($request),
            'goodsType' => $request->fragile ? self::FRAGILE_GOODS : 'ITN6',
            // the parcel's weight; the `default_weight` setting stands in only without one
            'weight' => $request->weightGrams ? round($request->weightGrams / 1000, 2) : (float) $this->setting('default_weight'),
            'totalQuantity' => 1,
            'itemsValue' => $this->major($request->cashOnDelivery),
            'priceCurrency' => 'EGP',
            'offerFee' => $request->insure ? $this->major($request->declaredValue) : null,
            // J&T documents no open-before-accepting flag: the instruction leads the remark, ahead of the waybill note
            'remark' => self::shorten(self::noted($request->allowOpen ? BostaProvider::ALLOW_OPEN_NOTE : '', $request->waybillNote, ' / '), 200),
            'sender' => $sender,
            'receiver' => $receiver,
            'items' => [array_filter([
                'itemType' => $request->fragile ? self::FRAGILE_GOODS : 'ITN6',
                'itemName' => self::shorten($request->description, 30),
                'number' => 1,
                'itemValue' => $this->major($request->declaredValue),
                'priceCurrency' => 'EGP',
                'desc' => self::shorten(self::noted($request->waybillNote, $request->description), 100),
            ], fn ($v) => $v !== '')],
        ]);
        $billCode = (string) $response->json('data.billCode');
        if ($billCode === '') {
            throw $this->refused($response, 'create');
        }
        $freight = $response->json('data.sumFreight');

        // txlogisticId is what cancelOrder takes: kept as the external id
        return new BookedShipment($request->reference, $billCode, null, is_numeric($freight) ? Money::fromDecimal((string) $freight, 'EGP') : null,
            ((string) $response->json('data.sortingCode')) ?: null);
    }

    /**
     * J&T's reference freight per waybill (waybill/getWaybillInfo, up to 1,000 at a time): `totalFreight`, else
     * `freight`. J&T calls these reference amounts; the monthly invoice is what is owed.
     */
    public function costs(array $trackingNumbers): array
    {
        $costs = [];
        foreach (array_chunk(array_values(array_unique($trackingNumbers)), 1000) as $chunk) {
            $response = $this->call('costs', 'waybill/getWaybillInfo', ['customerCode' => $this->setting('customer_code'), 'waybillNos' => $chunk]);
            foreach ((array) $response->json('data') as $row) {
                $amount = is_array($row) ? ($row['totalFreight'] ?? $row['freight'] ?? null) : null;
                if (is_numeric($amount) && isset($row['waybillNo'])) {
                    $costs[(string) $row['waybillNo']] = Money::fromDecimal((string) $amount, 'EGP');
                }
            }
        }

        return $costs;
    }

    /**
     * The sender block. J&T requires name, a phone, province, city, area and street: a booking without
     * one is refused here, before anything is sent, naming what is missing.
     *
     * @return array<string, string>
     */
    private function sender(ShipmentRequest $request): array
    {
        $sender = $this->senderOf($request);
        $missing = array_values(array_filter(['name', 'phone', 'governorate', 'city', 'area', 'address'], fn (string $key) => trim((string) ($sender[$key] ?? '')) === ''));
        if ($missing !== []) {
            throw CarrierException::refused('jnt create: the sender is incomplete, missing '.implode(', ', $missing));
        }
        $phone = self::localPhone((string) $sender['phone']);

        return [
            'name' => self::shorten((string) $sender['name'], 50), 'mobile' => $phone, 'phone' => $phone, 'countryCode' => 'EGY',
            'prov' => (string) $sender['governorate'], 'city' => (string) $sender['city'], 'area' => (string) $sender['area'],
            'street' => self::shorten((string) $sender['address'], 200),
        ];
    }

    /** @return array{sendStartTime?: string, sendEndTime?: string} */
    private function collectionWindow(ShipmentRequest $request): array
    {
        if ($request->collectFrom === null || $request->collectUntil === null) {
            return [];
        }

        return [
            'sendStartTime' => $request->collectFrom->setTimezone('Africa/Cairo')->format('Y-m-d H:i:s'),
            'sendEndTime' => $request->collectUntil->setTimezone('Africa/Cairo')->format('Y-m-d H:i:s'),
        ];
    }

    /** An Egyptian number as J&T's 11-character field takes it: 01xxxxxxxxx, without +20. */
    private static function localPhone(string $phone): string
    {
        $digits = (string) preg_replace('/\D+/', '', strtr($phone, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']));
        if (str_starts_with($digits, '20') && strlen($digits) === 12) {
            $digits = '0'.substr($digits, 2);
        }

        return substr($digits, 0, 11);
    }

    public function getLabel(string $trackingNumber, ?string $externalId): ShippingLabel
    {
        // printSize is required ("printSize not null"); 1 = the 100×150 mm label. Without printCod = 1 the label says COD but not how much
        $response = $this->call('label', 'order/printOrder', [...$this->business(), 'billCode' => $trackingNumber, 'printSize' => '1', 'printCod' => 1]);
        $pdf = base64_decode((string) $response->json('data.base64EncodeContent'), true);
        if ($pdf === false || $pdf === '') {
            throw $this->refused($response, 'label');
        }

        return new ShippingLabel($pdf);
    }

    public function track(string $trackingNumber, ?string $externalId): TrackingUpdate
    {
        $route = $this->history($trackingNumber, $externalId);

        return $route === [] ? new TrackingUpdate($trackingNumber, '', TrackingStatus::Created) : $route[array_key_last($route)];
    }

    /** The trace lists every scan the parcel had, so one call tells the whole route, oldest first. */
    public function history(string $trackingNumber, ?string $externalId): array
    {
        $response = $this->call('track', 'logistics/trace', ['billCodes' => $trackingNumber]);

        return collect((array) ($response->json('data.0.details') ?? []))->filter(fn ($scan) => is_array($scan))
            ->sortBy('scanTime')->map(fn (array $scan) => $this->update($trackingNumber, $scan))->values()->all();
    }

    public function cancel(string $trackingNumber, ?string $externalId): void
    {
        $this->call('cancel', 'order/cancelOrder', [
            ...$this->business(), 'orderType' => 2, 'txlogisticId' => $externalId ?? $trackingNumber, 'reason' => 'Cancelled by merchant',
        ]);
    }

    /** Recomputes the header digest over the pushed bizContent (see the TODO above). */
    public function verifyWebhook(Request $request): bool
    {
        $content = (string) $request->input('bizContent');
        $digest = (string) $request->header('digest');
        $key = $this->optional('private_key');

        return $key !== null && $content !== '' && $digest !== '' && hash_equals($this->sign($content.$key), $digest);
    }

    /** A track push: one bizContent with the waybill and its scans; each scan is one update. */
    public function parseWebhook(Request $request): array
    {
        $content = json_decode((string) $request->input('bizContent'), true);
        $billCode = (string) ($content['billCode'] ?? '');
        if ($billCode === '') {
            return [];
        }

        return collect((array) ($content['details'] ?? []))->sortBy('scanTime')->map(fn (array $scan) => $this->update($billCode, $scan))->values()->all();
    }

    /** J&T's push protocol expects exactly this reply (logistics/statusFeedback). */
    public function webhookAcknowledgement(): ?array
    {
        return ['code' => '1', 'msg' => 'success', 'data' => 'SUCCESS'];
    }

    /** `scanType` as numbered in the trace docs (logistics/query). */
    public static function statusMap(): array
    {
        return [
            '1' => TrackingStatus::PickedUp,        // express mail collection
            '2' => TrackingStatus::InTransit,       // warehouse scanning (disabled)
            '3' => TrackingStatus::InTransit,       // mail scanning
            '4' => TrackingStatus::InTransit,       // arrival scanning
            '5' => TrackingStatus::InTransit,       // out of warehouse
            '6' => TrackingStatus::InTransit,       // inbound
            '7' => TrackingStatus::Unknown,         // proxy revenue scan
            '8' => TrackingStatus::OutForDelivery,  // express take-out (delivery scan)
            '9' => TrackingStatus::InTransit,       // outbound
            '10' => TrackingStatus::Delivered,      // signing for express mail
            '11' => TrackingStatus::DeliveryFailed, // problem scan
            '12' => TrackingStatus::OnHold,         // warehousing of stored parts
            '13' => TrackingStatus::Returned,       // return signature
            '14' => TrackingStatus::Returning,      // return scan
            '15' => TrackingStatus::InTransit,      // forward scan
        ];
    }

    /** @param  array<string, mixed>  $scan */
    private function update(string $billCode, array $scan): TrackingUpdate
    {
        $code = (string) ($scan['scanTypeCode'] ?? $scan['scanType'] ?? '');
        $time = isset($scan['scanTime']) ? rescue(fn () => CarbonImmutable::parse((string) $scan['scanTime']), null, false) : null;

        return new TrackingUpdate($billCode, $code, self::mapStatus($code), $time, "{$billCode}:{$code}:".($scan['scanTime'] ?? ''),
            isset($scan['probleDescription']) ? mb_substr((string) $scan['probleDescription'], 0, 200) : null,
            self::place($scan));
    }

    /**
     * Where the scan happened: the branch's city and province ("إمبابة، الجيزة"; one name when they are the same),
     * else the branch's own name ("GI-Imbaba BR"), else nothing.
     *
     * @param  array<string, mixed>  $scan
     */
    private static function place(array $scan): ?string
    {
        $text = fn (string $key): string => is_scalar($scan[$key] ?? null) ? trim((string) $scan[$key]) : '';
        $names = array_values(array_unique(array_filter([$text('scanNetworkCity'), $text('scanNetworkProvince')])));
        if ($names !== []) {
            return implode('، ', $names);
        }

        return $text('scanNetworkName') ?: null;
    }

    /**
     * J&T's sandbox counts a call toward "joint debugging" only with the account's `?uuid=` (Sandbox Mgt page);
     * production has no uuid, so the address stays as it is.
     */
    protected function url(string $path): string
    {
        $uuid = $this->optional('uuid');

        return parent::url($path).($uuid === null ? '' : '?uuid='.rawurlencode($uuid));
    }

    /** @return array{customerCode: string, digest: string} */
    private function business(): array
    {
        $code = $this->setting('customer_code');
        $cipher = strtoupper(md5($this->setting('customer_password').self::PASSWORD_SALT));

        return ['customerCode' => $code, 'digest' => $this->sign($code.$cipher.$this->setting('private_key'))];
    }

    private function sign(string $value): string
    {
        return base64_encode(md5($value, true));
    }

    /** @param  array<string, mixed>  $biz */
    private function call(string $operation, string $path, array $biz): Response
    {
        $content = json_encode(array_filter($biz, fn ($v) => $v !== null), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $response = $this->http->send($this->carrier, $operation, 'POST', $this->url($path), fn (PendingRequest $r) => $r->withHeaders([
            'apiAccount' => $this->setting('api_account'),
            'digest' => $this->sign($content.$this->setting('private_key')),
            'timestamp' => (string) (int) (microtime(true) * 1000),
        ]), ['bizContent' => $content], asForm: true, logBody: $biz);

        if ($response->failed() || (string) $response->json('code') !== '1') {
            throw $this->refused($response, $operation);
        }

        return $response;
    }
}
