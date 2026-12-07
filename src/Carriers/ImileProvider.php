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
 * iMile, from its official developer portal (https://developer.imile.com, "APIs" section: the same pages
 * for every country, Egypt (EGY) included). The portal is a single-page app; its pages are served as JSON by
 * https://developer.imile.com/third/web/api/doc/detail?id=… (header `lang: en_US` for English). Pages used:
 * Introduction (id 1825830683510648833), Signature rules (1826162720868216833), Access Token
 * (1825742952067575809), Order Creation V2 (1825424852428337153), Order Track Query (Single)
 * (1826891449751908354), Cancel an Order (1806625144265289729), Reprint AWB Label (1826892556553236482).
 * Hosts: test https://uat-openapi.52imile.cn, production https://openapi.imile.com. iMile issues the
 * `customer_id`, the secret key ("APIKey" / "Sign Key") and the `logistics_product_code`.
 *
 * Every call is a POST of one JSON envelope: customerId, accessToken, signMethod, format, version, timestamp,
 * timeZone, `param` (the operation's own fields) and `sign`. The signature (Signature rules page): the
 * envelope's keys but `param` and `sign` sorted by ASCII, each written key then value, the JSON of `param`
 * after them, the secret key at both ends, MD5 in upper-case hex (signature(), checked against the page's
 * worked example). The token (POST /auth/accessToken/grant, signed without `accessToken`) lives two hours
 * and is cached until shortly before then. iMile answers HTTP 200 with its own `code` ("200" is success):
 * any other code is a refusal with its `message`, except its rate-limit / server-busy codes (transient).
 *
 * Fragile: iMile has no fragile flag; the waybill note goes in `deliveryRequirements`. Allow-open is
 * `isSupportUnpack` "1". Insurance has no per-parcel option; the declared value goes in `clientDeclaredValue`.
 *
 * TODO(imile): the "Data Dictionary - Track Status" the tracking page points to is not published on the
 *              portal; statusMap() lists only the two codes the pages show (SubmitOrder, ReturnArrive).
 *              Ask iMile for the full track-status list.
 * TODO(imile): `zipCode` is marked required for sender and consignee, but our Egyptian addresses carry
 *              none and the docs give no Egyptian rule; it is left out. Confirm with iMile.
 * TODO(imile): `totalVolume` (cm³) is required and parcels aren't measured here: it comes from the
 *              `default_volume` setting and is left out (iMile then says why) when that is unset.
 * TODO(imile): iMile keeps its own city list (error 40025 "recipient city does not exist") that the
 *              portal doesn't publish; the governorate's English name goes in `province`, the typed
 *              city in `city`. Ask iMile which Egyptian city / area names it accepts.
 * TODO(imile): Reprint AWB Label takes `orderCode` and an `orderCodeType` whose values aren't listed;
 *              we send the waybill number (the page's example is one) and no type.
 * TODO(imile): signMethod SHA256 is named but not demonstrated (encoding, case), so only MD5 is used.
 * Return pickups: a "Reverse" order (orderType 200) needs the original waybill number, which a
 * ShipmentRequest doesn't carry, so createReturnPickup stays not implemented.
 * Webhooks: the portal documents no push of track updates, so none is accepted.
 */
class ImileProvider extends CarrierProvider
{
    /** `orderType` 100 = Delivery (DropShip) order (Order Creation V2) */
    private const ORDER_DELIVERY = '100';

    /** iMile's own `code`s that mean try again later (Introduction: 412 current limit, 500 server, 501 busy). */
    private const BUSY = ['412', '500', '501'];

    /** iMile's `code`s for a token it doesn't take (Introduction: 402 access token empty, 407 invalid token). */
    private const TOKEN_REJECTED = ['402', '407'];

    /** Seconds before iMile's own expiry that a cached token is dropped. */
    private const TOKEN_MARGIN = 300;

    private const VERSION = '1.0.0';

    private const SIGN_METHOD = 'MD5';

    /** For the courier, when the shopper may open the parcel before accepting it. */
    public const ALLOW_OPEN_NOTE = 'ALLOWED TO OPEN BEFORE ACCEPTING - يسمح بفتح الشحنة قبل الاستلام';

    /** Our order number is iMile's `orderNo`, kept as the external id: cancelling asks for it as `orderCode`. */
    public function createShipment(ShipmentRequest $request): BookedShipment
    {
        $data = $this->call('create', 'client/order/v2/createOrder', $this->order($request));
        $waybill = (string) ($data['expressNo'] ?? '');
        if ($waybill === '') {
            throw CarrierException::refused('imile create: the answer carried no expressNo');
        }

        return new BookedShipment($request->reference, $waybill);
    }

    public function getLabel(string $trackingNumber, ?string $externalId): ShippingLabel
    {
        $data = $this->call('label', 'client/order/reprintOrder', ['orderCode' => $trackingNumber]);
        $pdf = is_string($encoded = $data['imileAwb'] ?? null) ? base64_decode($encoded, true) : false;
        if ($pdf === false || ! str_starts_with($pdf, '%PDF')) {
            throw CarrierException::refused('imile label: the answer carried no base64 PDF in imileAwb');
        }

        return new ShippingLabel($pdf);
    }

    public function track(string $trackingNumber, ?string $externalId): TrackingUpdate
    {
        // orderType 1 = waybill number, language 2 = English (Order Track Query)
        $data = $this->call('track', 'client/track/getOne', ['orderType' => '1', 'language' => '2', 'orderNo' => $trackingNumber]);
        $status = (string) ($data['latestStatus'] ?? '');
        $locus = $data['latestLocus'] ?? null;

        return new TrackingUpdate(
            $trackingNumber, $status, self::mapStatus($status),
            self::moment($data['latestStatusTime'] ?? null, $data['timeZone'] ?? null),
            null,
            is_string($locus) && $locus !== '' ? mb_substr($locus, 0, 200) : null,
        );
    }

    /** Only before iMile's rider picks the parcel up (Cancel an Order); after that, through iMile's web portal. */
    public function cancel(string $trackingNumber, ?string $externalId): void
    {
        $this->call('cancel', 'client/order/deleteOrder', ['orderCode' => $externalId ?? $trackingNumber, 'waybillNo' => $trackingNumber]);
    }

    public function verifyWebhook(Request $request): bool
    {
        return false;
    }

    public function parseWebhook(Request $request): array
    {
        return [];
    }

    /** Only the `latestStatus` codes iMile's pages show; its status dictionary isn't published (see TODO). */
    public static function statusMap(): array
    {
        return [
            'SubmitOrder' => TrackingStatus::Created,    // "Order Submitted." (Signature rules example)
            'ReturnArrive' => TrackingStatus::Returning, // "【… Return Center】Shipment received." (Order Track Query)
        ];
    }

    /**
     * iMile's signature (Signature rules page): the common fields but `param` and `sign`, sorted by key in
     * ASCII order and written key then value, the JSON of `param` after them, the secret key at both ends,
     * MD5 in upper-case hex.
     *
     * @param  array<string, string>  $common  customerId, accessToken (not when asking for a token), signMethod, format, version, timestamp, timeZone
     */
    public static function signature(array $common, string $param, string $secretKey): string
    {
        unset($common['param'], $common['sign']);
        ksort($common, SORT_STRING);
        $joined = '';
        foreach ($common as $key => $value) {
            $joined .= $key.$value;
        }

        return strtoupper(md5($secretKey.$joined.$param.$secretKey));
    }

    /**
     * Order Creation V2: a delivery (DropShip) order from your location to the shopper.
     *
     * @return array<string, mixed>
     */
    private function order(ShipmentRequest $request): array
    {
        $sender = (array) ($this->settings['sender'] ?? []);
        $weight = $request->weightGrams !== null ? round($request->weightGrams / 1000, 3) : (float) $this->optional('default_weight');
        $volume = $this->optional('default_volume');
        $pickup = $this->optional('pickup_service');
        $cod = $request->cashOnDelivery->minor > 0;
        $requirements = self::noted($request->waybillNote, $request->allowOpen ? self::ALLOW_OPEN_NOTE : '', ' / ');

        return [
            'orderNo' => $request->reference,
            'orderType' => self::ORDER_DELIVERY,
            'serviceInfo' => array_filter([
                'logisticsProductCode' => $this->setting('logistics_product_code'),
                'pickupService' => $pickup !== null ? (int) $pickup : null,
                'deliveryRequirements' => $requirements !== '' ? mb_substr($requirements, 0, 200) : null,
                'isSupportUnpack' => $request->allowOpen ? '1' : '0',
            ], fn ($v) => $v !== null),
            'packageInfo' => array_filter([
                'paymentMethod' => $cod ? 'Cash' : 'PPD',
                'collectingMoney' => $cod ? $this->major($request->cashOnDelivery) : 0,
                'codCurrency' => $cod ? $request->cashOnDelivery->currency : null,
                'clientDeclaredValue' => $this->major($request->declaredValue),
                'clientDeclaredCurrency' => 'Local',
                'goodsType' => 'Normal',
                'totalVolume' => $volume !== null ? (float) $volume : null,
                'grossWeight' => $weight > 0 ? $weight : null,
                'totalCount' => max(1, $request->pieces),
            ], fn ($v) => $v !== null),
            'skuInfos' => [array_filter([
                'skuName' => mb_substr($request->description, 0, 200),
                'skuQty' => 1,
                'skuDeclaredValue' => $this->major($request->declaredValue),
                'skuWeight' => $weight > 0 ? $weight : null,
            ], fn ($v) => $v !== null)],
            'senderInfo' => self::address([
                'contacts' => $sender['name'] ?? null,
                'phone' => $sender['phone'] ?? null,
                'addressType' => 'seller',
                'province' => self::province($sender['governorate'] ?? null),
                'city' => $sender['city'] ?? null,
                'area' => $sender['area'] ?? null,
                'address' => $sender['address'] ?? null,
            ]),
            'consigneeInfo' => self::address([
                'contacts' => $request->receiverName,
                'phone' => $request->receiverPhone,
                'backupPhone' => $request->receiverSecondPhone,
                'email' => $request->receiverEmail,
                'addressType' => 'customer',
                'province' => self::province($request->governorate),
                'city' => $request->city,
                'area' => $request->locality ?: $request->area,
                'address' => implode(', ', array_filter([$request->addressLine, $request->building, $request->floor, $request->apartment])),
                'address2' => $request->locality && $request->area ? $request->area : null,
                'longitude' => $request->longitude,
                'latitude' => $request->latitude,
            ]),
        ];
    }

    /**
     * An address in Egypt (`country` "EGY": iMile's country list uses alpha-3 codes), blanks dropped.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private static function address(array $fields): array
    {
        return array_filter(['country' => 'EGY', ...$fields], fn ($v) => $v !== null && $v !== '');
    }

    private static function province(?string $governorate): ?string
    {
        return Governorate::tryFrom((string) $governorate)?->label('en');
    }

    /**
     * One signed call; iMile's `data` back. A token iMile no longer takes is dropped and asked for once more.
     *
     * @param  array<string, mixed>  $param
     * @return array<string, mixed>
     */
    private function call(string $operation, string $path, array $param, bool $retried = false): array
    {
        $response = $this->post($operation, $path, $param, $this->token());
        if (! $retried && in_array((string) $response->json('code'), self::TOKEN_REJECTED, true)) {
            Cache::forget($this->tokenKey());

            return $this->call($operation, $path, $param, true);
        }
        $this->ensureSucceeded($response, $operation);
        $data = $response->json('data');

        return is_array($data) ? $data : [];
    }

    /** The access token (POST /auth/accessToken/grant), cached per host and customer until shortly before it expires. */
    private function token(): string
    {
        $cached = Cache::get($key = $this->tokenKey());
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        $response = $this->post('token', 'auth/accessToken/grant', ['grantType' => 'clientCredential'], null);
        $this->ensureSucceeded($response, 'token');
        $token = $response->json('data.accessToken');
        if (! is_string($token) || $token === '') {
            throw CarrierException::refused('imile token: the answer carried no accessToken');
        }
        $ttl = (int) ($response->json('data.expiresIn') ?? 7200) - self::TOKEN_MARGIN;
        if ($ttl > 0) {
            Cache::put($key, $token, now()->addSeconds($ttl));
        }

        return $token;
    }

    private function tokenKey(): string
    {
        return 'imile:token:'.md5($this->setting('base_url').$this->setting('customer_id'));
    }

    /**
     * The envelope, signed, sent as the very JSON that was signed (so `param` reads the same on both sides).
     * The log gets the envelope without its token and signature.
     *
     * @param  array<string, mixed>  $param
     */
    private function post(string $operation, string $path, array $param, ?string $token): Response
    {
        $common = array_filter([
            'customerId' => $this->setting('customer_id'),
            'accessToken' => $token,
            'signMethod' => self::SIGN_METHOD,
            'format' => 'json',
            'version' => self::VERSION,
            'timestamp' => (string) (int) (microtime(true) * 1000),
            'timeZone' => self::timeZone(),
        ], fn ($v) => $v !== null);
        $paramJson = self::json($param);
        $sign = self::signature($common, $paramJson, $this->setting('secret_key'));
        $body = '{"sign":'.self::json($sign).','.substr(self::json($common), 1, -1).',"param":'.$paramJson.'}';
        $logged = array_diff_key($common, ['accessToken' => true]);

        return $this->http->send($this->carrier, $operation, 'POST', $this->url($path),
            fn (PendingRequest $r) => $r->withBody($body, 'application/json'), logBody: [...$logged, 'param' => $param]);
    }

    private function ensureSucceeded(Response $response, string $operation): void
    {
        $code = (string) $response->json('code');
        if (in_array($code, self::BUSY, true)) {
            throw CarrierException::down("imile {$operation}: code {$code}");
        }
        if ($response->failed() || $code !== '200') {
            throw $this->refused($response, $operation);
        }
    }

    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** The caller's time zone as iMile writes it ("+2"), from the shop's zone (couriers-eg.timezone). */
    private static function timeZone(): string
    {
        $minutes = (int) CarbonImmutable::now((string) config('couriers-eg.timezone', 'Africa/Cairo'))->utcOffset();

        return sprintf('%+d', intdiv($minutes, 60));
    }

    /** "2024-08-06 22:08:39" read in iMile's zone for it ("GMT+08:00"; UTC when it names none). */
    private static function moment(mixed $time, mixed $zone): ?CarbonImmutable
    {
        if (! is_string($time) || $time === '') {
            return null;
        }
        $offset = is_string($zone) && preg_match('/([+-])(\d{1,2})(?::(\d{2}))?/', $zone, $m)
            ? sprintf('%s%02d:%s', $m[1], (int) $m[2], $m[3] ?? '00')
            : '+00:00';
        try {
            return CarbonImmutable::createFromFormat('Y-m-d H:i:s', $time, $offset) ?: null;
        } catch (\Throwable) {
            return null;
        }
    }
}
