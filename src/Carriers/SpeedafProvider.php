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

/**
 * Speedaf Express, from its official interface documentation (https://apis.speedaf.com/doc/en/index.html,
 * "Interface documentation of Speedaf"): create_order.html, order_print.html, track_query.html and
 * cancel_order.html under https://apis.speedaf.com/doc/en/. Egypt (EG) is one of its listed destination
 * countries (create_order annex 2; the third-party track push examples use EG / "EG-DC").
 *
 * Every call is a POST to `…?appCode={appCode}&timestamp={ms}`. The body is the JSON
 * `{"data": "<business JSON as a string>", "sign": md5(timestamp . secretKey . data)}`, encrypted with
 * DES/CBC/PKCS5Padding under the secretKey with the IV 12 34 56 78 90 AB CD EF, and sent Base64 encoded.
 * A successful answer is `{"success": true, "data": "<Base64 DES of the result JSON>"}`; a failed one is
 * `{"success": false, "error": {"code", "message"}}`. The server drops a call older than 30 seconds or
 * from an IP that is not on the account's whitelist (error 10005): register the server's IP with Speedaf.
 * Single DES is run as 3DES with the key repeated three times (identical by construction), because
 * OpenSSL 3 only offers plain DES through its legacy provider; the docs' own example
 * (timestamp 1626145617859, key 12345678, data "123456") reproduces byte for byte.
 *
 * Fragile: Speedaf has no fragile flag (goodsType IT01–IT07 has none), so the waybill note travels in
 * `remark`. Insurance: `blInsure` on the item and the declared value in `insurePrice`.
 * Allow-open-on-delivery: `isAllowOpen`.
 *
 * TODO(speedaf): the receiver's region / city / area are sent as names (governorate, town, area). Speedaf
 *                keeps its own area list (area_query / new/area_query_new); whether names must match it
 *                exactly is not stated. Map them through that list if bookings are refused.
 * TODO(speedaf): `payMethod` (PA01 cash / PA02 monthly), `platformSource` and `customerCode` are
 *                "Speedaf provide": the PA02 default (setting `pay_method`) must be confirmed with Speedaf.
 * TODO(speedaf): `battery` is required per item; the adapter sends 0 (no battery) as ShipmentRequest has no such flag.
 * TODO(speedaf): the track-subscribe callback (track_subscribe.html) documents its payload but not how
 *                it is authenticated or whether it is encrypted, so webhooks are refused here; poll track().
 * TODO(speedaf): the general section says `Content-Type: text/plain`, each interface page says
 *                `application/json` and so does the docs' PHP example; this adapter follows the latter.
 * The "New -" interfaces (2022+: area_query_new, tariff, query_order) describe an unencrypted body
 * instead; none of them is used here. Return pickups are not documented.
 * `parcelWeight` (kg) is the parcel's (ShipmentRequest::weightGrams); the `default_weight` setting stands in when there is none.
 */
class SpeedafProvider extends CarrierProvider
{
    /** The DES initialisation vector the docs fix for every call. */
    private const IV = "\x12\x34\x56\x78\x90\xAB\xCD\xEF";

    /** goodsType IT01 = "Normal" */
    private const NORMAL_GOODS = 'IT01';

    /** labelType 5 = "2sheets with logo (10×15)" */
    private const DEFAULT_LABEL_TYPE = 5;

    public function createShipment(ShipmentRequest $request): BookedShipment
    {
        $sender = (array) ($this->settings['sender'] ?? []);
        $governorate = Governorate::tryFrom((string) $request->governorate)?->label('en') ?? $request->city;
        $town = $request->locality ?? $request->city;
        $address = implode(', ', array_filter([$request->addressLine, $request->building, $request->floor, $request->apartment], fn (?string $part) => $part !== null && $part !== ''));

        $data = $this->call('create', 'open-api/express/order/createOrder', array_filter([
            'customOrderNo' => $request->reference,
            'customerCode' => $this->setting('customer_code'),
            'platformSource' => $this->setting('platform_source'),
            'parcelType' => 'PT01',
            'deliveryType' => 'DE01',
            'transportType' => 'TT01',
            'shipType' => 'ST01',
            'payMethod' => $this->optional('pay_method') ?? 'PA02',
            'pickUpAging' => 0,
            'isAllowOpen' => $request->allowOpen ? 1 : 0,
            'acceptName' => $request->receiverName,
            'acceptMobile' => $request->receiverPhone,
            'acceptPhone' => $request->receiverSecondPhone,
            'acceptEmail' => $request->receiverEmail,
            'acceptAddress' => $address,
            'acceptCountryCode' => 'EG',
            'acceptCountryName' => 'Egypt',
            'acceptProvinceName' => $governorate,
            'acceptCityName' => $town,
            'acceptDistrictName' => $request->area ?? $town,
            'sendName' => $sender['name'] ?? null,
            'sendMobile' => $sender['phone'] ?? null,
            'sendAddress' => $sender['address'] ?? null,
            'sendCountryCode' => 'EG',
            'sendCountryName' => 'Egypt',
            'sendProvinceName' => $sender['governorate'] ?? null,
            'sendCityName' => $sender['city'] ?? null,
            'sendDistrictName' => $sender['area'] ?? $sender['city'] ?? null,
            // the parcel's weight; the `default_weight` setting stands in only without one
            'parcelWeight' => $request->weightGrams ? round($request->weightGrams / 1000, 3) : (float) $this->setting('default_weight'),
            'piece' => 1,
            'goodsQTY' => $request->pieces,
            'parcelValue' => $this->major($request->declaredValue),
            'parcelCurrencyType' => 'EGP',
            'codFee' => $this->major($request->cashOnDelivery),
            'currencyType' => 'EGP',
            'insurePrice' => $request->insure ? $this->major($request->declaredValue) : null,
            'remark' => mb_substr($request->waybillNote, 0, 200),
            'itemList' => [[
                'sku' => mb_substr($request->reference, 0, 50),
                'goodsName' => mb_substr($request->description, 0, 100),
                'goodsNameDialect' => mb_substr($request->description, 0, 100),
                'goodsQTY' => $request->pieces,
                'goodsValue' => $this->major($request->declaredValue),
                'currencyType' => 'EGP',
                'goodsType' => self::NORMAL_GOODS,
                'blInsure' => $request->insure ? 1 : 0,
                'battery' => 0,
            ]],
        ], fn ($value) => $value !== null && $value !== ''));

        $billCode = (string) ($data['billCode'] ?? '');
        if ($billCode === '' || ($data['success'] ?? true) === false) {
            throw CarrierException::refused('speedaf create: '.mb_substr((string) ($data['message'] ?? 'no waybill number'), 0, 300));
        }

        return new BookedShipment(($data['customerOrderNo'] ?? null) ?: $request->reference, $billCode);
    }

    /** The label as Base64 when Speedaf includes it, else its hosted PDF link. */
    public function getLabel(string $trackingNumber, ?string $externalId): ShippingLabel
    {
        $data = $this->call('label', 'open-api/express/order/print', [
            'waybillNoList' => [$trackingNumber],
            'labelType' => (int) ($this->optional('label_type') ?? self::DEFAULT_LABEL_TYPE),
        ]);
        $label = collect((array) ($data['orderLabels'] ?? []))->firstWhere('waybillNo', $trackingNumber) ?? ($data['orderLabels'][0] ?? []);

        $pdf = base64_decode((string) ($label['labelBase64'] ?? ''), true);
        if ($pdf !== false && $pdf !== '') {
            return new ShippingLabel($pdf);
        }
        $url = (string) (($label['labelUrl'] ?? '') ?: ($data['urls'][0] ?? ''));
        if ($url === '') {
            throw CarrierException::refused('speedaf label: no label for '.$trackingNumber);
        }

        return new ShippingLabel(null, url: $url);
    }

    public function track(string $trackingNumber, ?string $externalId): TrackingUpdate
    {
        $data = $this->call('track', 'open-api/express/track/query', ['mailNoList' => [$trackingNumber]]);
        $waybill = collect($data)->firstWhere('mailNo', $trackingNumber) ?? ($data[0] ?? []);
        $latest = collect((array) ($waybill['tracks'] ?? []))->sortByDesc('time')->first();
        if ($latest === null) {
            return new TrackingUpdate($trackingNumber, '', TrackingStatus::Created);
        }

        $code = (string) ($latest['action'] ?? '');
        $time = isset($latest['time']) ? rescue(fn () => CarbonImmutable::parse((string) $latest['time']), null, false) : null;
        $note = ($latest['msgEng'] ?? null) ?: ($latest['msgLoc'] ?? null);

        return new TrackingUpdate($trackingNumber, $code, self::mapStatus($code), $time, "{$trackingNumber}:{$code}:".($latest['time'] ?? ''),
            $note === null ? null : mb_substr((string) $note, 0, 200));
    }

    /** Works only before the parcel is picked up (cancel_order.html); Speedaf answers per waybill. */
    public function cancel(string $trackingNumber, ?string $externalId): void
    {
        $data = $this->call('cancel', 'open-api/express/order/cancelOrder', [[
            'customerCode' => $this->setting('customer_code'),
            'billCode' => $trackingNumber,
            'cancelReason' => 'Cancelled by merchant',
        ]]);
        $result = collect($data)->firstWhere('billCode', $trackingNumber) ?? ($data[0] ?? []);
        if (($result['success'] ?? false) !== true) {
            throw CarrierException::refused('speedaf cancel: '.mb_substr((string) ($result['message'] ?? 'not cancelled'), 0, 300));
        }
    }

    /** How Speedaf authenticates its track callback is not documented (see the TODO): refused. */
    public function verifyWebhook(Request $request): bool
    {
        return false;
    }

    public function parseWebhook(Request $request): array
    {
        return [];
    }

    /** `action` as listed in track_query.html (its Chinese edition for the meaning: 5 = 已签收 signed for, 730 = 退货签收 return signed for). */
    public static function statusMap(): array
    {
        return [
            '10' => TrackingStatus::Created,          // Ordered
            '-10' => TrackingStatus::Cancelled,       // Canceled
            '150' => TrackingStatus::InTransit,       // Inbound (warehouse)
            '181' => TrackingStatus::InTransit,       // Packaged
            '190' => TrackingStatus::InTransit,       // Outbound
            '402' => TrackingStatus::InTransit,       // Customs declaration
            '220' => TrackingStatus::InTransit,       // Flight departed
            '230' => TrackingStatus::InTransit,       // Flight landed
            '360' => TrackingStatus::InTransit,       // In clearance
            '401' => TrackingStatus::OnHold,          // Clearance exception
            '370' => TrackingStatus::InTransit,       // Clearance completed
            '1' => TrackingStatus::PickedUp,          // Picked
            '2' => TrackingStatus::InTransit,         // Departed
            '3' => TrackingStatus::InTransit,         // Arrived
            '4' => TrackingStatus::OutForDelivery,    // In delivery
            '5' => TrackingStatus::Delivered,         // Collected (signed for)
            '-710' => TrackingStatus::Returning,      // Returning
            '730' => TrackingStatus::Returned,        // Returned (return signed for)
            '18' => TrackingStatus::OnHold,           // Self collect (self-pickup scan)
            '16' => TrackingStatus::OnHold,           // Delivered by franchisee (stored at a third-party pickup point)
        ];
    }

    /** md5(timestamp . secretKey . data), lowercase hex, as in the docs' examples. */
    public static function sign(string $timestamp, string $secretKey, string $data): string
    {
        return md5($timestamp.$secretKey.$data);
    }

    /** DES/CBC/PKCS5Padding under the first 8 bytes of the key (as Java's DESKeySpec takes it), Base64 encoded. */
    public static function encrypt(string $plain, string $secretKey): string
    {
        $key = substr($secretKey, 0, 8);

        return (string) openssl_encrypt($plain, 'des-ede3-cbc', $key.$key.$key, 0, self::IV);
    }

    public static function decrypt(string $cipher, string $secretKey): ?string
    {
        $key = substr($secretKey, 0, 8);
        $plain = openssl_decrypt($cipher, 'des-ede3-cbc', $key.$key.$key, 0, self::IV);

        return $plain === false ? null : $plain;
    }

    /**
     * One signed, encrypted call; the decrypted `data` back.
     *
     * @param  array<int|string, mixed>  $business
     * @return array<int|string, mixed>
     */
    private function call(string $operation, string $path, array $business): array
    {
        $secret = $this->setting('secret_key');
        $timestamp = (string) (int) (microtime(true) * 1000);
        $json = json_encode($business, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $body = self::encrypt(json_encode(['data' => $json, 'sign' => self::sign($timestamp, $secret, $json)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $secret);
        $url = $this->url($path).'?'.http_build_query(['appCode' => $this->setting('app_code'), 'timestamp' => $timestamp]);

        $response = $this->http->send($this->carrier, $operation, 'POST', $url,
            fn (PendingRequest $r) => $r->withBody($body, 'application/json'), logBody: $business);

        if ($response->failed() || $response->json('success') !== true) {
            throw $this->refused($response, $operation, $this->errorMessage($response));
        }

        $data = $response->json('data');
        if (is_string($data)) {
            $data = json_decode((string) self::decrypt($data, $secret), true);
        }

        return is_array($data) ? $data : [];
    }

    /** Speedaf's `error.code` and `error.message`, when the failure carries them. */
    private function errorMessage(Response $response): ?string
    {
        $error = $response->json('error');
        if (! is_array($error)) {
            return null;
        }

        return trim(($error['code'] ?? '').' '.($error['message'] ?? '')) ?: null;
    }
}
