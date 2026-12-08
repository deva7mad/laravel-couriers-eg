<?php

namespace Deva7mad\LaravelCouriersEg\Carriers;

use Carbon\CarbonImmutable;
use Deva7mad\LaravelCouriersEg\Data\BookedShipment;
use Deva7mad\LaravelCouriersEg\Data\ShipmentRequest;
use Deva7mad\LaravelCouriersEg\Data\ShippingLabel;
use Deva7mad\LaravelCouriersEg\Data\TrackingUpdate;
use Deva7mad\LaravelCouriersEg\Enums\TrackingStatus;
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
 * TODO(jnt): receiver prov/city/area must match J&T's address list (errors 145003060–62); the adapter sends
 *            the governorate's English name and the receiver's city/area — map them via the PCA lookup if refused.
 * `weight` (kg) is the parcel's (ShipmentRequest::weightGrams); the `default_weight` setting stands in when there is none.
 * Without J&T API access, set `by_hand` and the manager builds ManualProvider instead (quotes still work).
 */
class JntProvider extends CarrierProvider
{
    private const PASSWORD_SALT = 'jadada236t2';

    /** goodsType / itemType ITN7 = "Fragile Items" */
    private const FRAGILE_GOODS = 'ITN7';

    public function createShipment(ShipmentRequest $request): BookedShipment
    {
        $receiver = array_filter([
            'name' => $request->receiverName,
            'mobile' => $request->receiverPhone,
            'phone' => $request->receiverSecondPhone ?? $request->receiverPhone,
            'countryCode' => 'EGY',
            'prov' => $request->city,
            'city' => $request->area ?? $request->city,
            'area' => $request->area ?? $request->city,
            'street' => $request->addressLine,
            'building' => $request->building,
            'floor' => $request->floor,
            'flats' => $request->apartment,
            'longitude' => $request->longitude,
            'latitude' => $request->latitude,
        ], fn ($v) => $v !== null && $v !== '');
        $sender = (array) ($this->settings['sender'] ?? []);

        $response = $this->call('create', 'order/addOrder', [
            ...$this->business(),
            'txlogisticId' => $request->reference,
            // required ("Pay type error" without it). PP_PM: the merchant settles freight monthly with J&T (setting `pay_type`)
            'payType' => $this->optional('pay_type') ?? 'PP_PM',
            'expressType' => 'EZ',
            'deliveryType' => '04',
            'operateType' => 1,
            'goodsType' => $request->fragile ? self::FRAGILE_GOODS : 'ITN6',
            // the parcel's weight; the `default_weight` setting stands in only without one
            'weight' => $request->weightGrams ? round($request->weightGrams / 1000, 2) : (float) $this->setting('default_weight'),
            'totalQuantity' => 1,
            'itemsValue' => $this->major($request->cashOnDelivery),
            'priceCurrency' => 'EGP',
            'offerFee' => $request->insure ? $this->major($request->declaredValue) : null,
            'remark' => mb_substr($request->waybillNote, 0, 200),
            'sender' => array_filter([
                'name' => $sender['name'] ?? null, 'mobile' => $sender['phone'] ?? null, 'phone' => $sender['phone'] ?? null, 'countryCode' => 'EGY',
                'prov' => $sender['governorate'] ?? null, 'city' => $sender['city'] ?? null, 'area' => $sender['area'] ?? null, 'street' => $sender['address'] ?? null,
            ]),
            'receiver' => $receiver,
            'items' => [[
                'itemType' => $request->fragile ? self::FRAGILE_GOODS : 'ITN6',
                'itemName' => mb_substr($request->description, 0, 100),
                'number' => 1,
                'itemValue' => $this->major($request->declaredValue),
                'priceCurrency' => 'EGP',
                'desc' => mb_substr($request->waybillNote, 0, 200),
            ]],
        ]);
        $billCode = (string) $response->json('data.billCode');
        if ($billCode === '') {
            throw $this->refused($response, 'create');
        }

        // txlogisticId is what cancelOrder takes: kept as the external id
        return new BookedShipment($request->reference, $billCode);
    }

    public function getLabel(string $trackingNumber, ?string $externalId): ShippingLabel
    {
        // printSize is required ("printSize not null"); 1 = the 100×150 mm label
        $response = $this->call('label', 'order/printOrder', [...$this->business(), 'billCode' => $trackingNumber, 'printSize' => '1']);
        $pdf = base64_decode((string) $response->json('data.base64EncodeContent'), true);
        if ($pdf === false || $pdf === '') {
            throw $this->refused($response, 'label');
        }

        return new ShippingLabel($pdf);
    }

    public function track(string $trackingNumber, ?string $externalId): TrackingUpdate
    {
        $response = $this->call('track', 'logistics/trace', ['billCodes' => $trackingNumber]);
        $latest = collect((array) ($response->json('data.0.details') ?? []))->sortByDesc('scanTime')->first();
        if ($latest === null) {
            return new TrackingUpdate($trackingNumber, '', TrackingStatus::Created);
        }

        return $this->update($trackingNumber, $latest);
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
            isset($scan['probleDescription']) ? mb_substr((string) $scan['probleDescription'], 0, 200) : null);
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
