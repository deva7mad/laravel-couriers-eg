<?php

namespace Deva7mad\LaravelCouriersEg\Carriers;

use Carbon\CarbonImmutable;
use Deva7mad\LaravelCouriersEg\Data\BookedShipment;
use Deva7mad\LaravelCouriersEg\Data\ShipmentRequest;
use Deva7mad\LaravelCouriersEg\Data\ShippingLabel;
use Deva7mad\LaravelCouriersEg\Data\TrackingUpdate;
use Deva7mad\LaravelCouriersEg\Enums\TrackingStatus;
use Deva7mad\LaravelCouriersEg\Exceptions\CarrierException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * UPS, from UPS's own OpenAPI specs (github.com/UPS-API/api-documentation, the source of developer.ups.com/api/reference):
 * OAuthClientCredentials.yaml, Shipping.yaml (Ship v2409, Void, Label Recovery v1), Tracking.yaml (Track v1) and
 * UPSTrackAlert.yaml (v2). Hosts: wwwcie.ups.com (Customer Integration Environment) and onlinetools.ups.com.
 *
 * Auth: OAuth client credentials. POST /security/v1/oauth/token with the app's Client ID and Secret as HTTP Basic
 * and the UPS account number as `x-merchant-id`; the bearer token is kept in the cache (key: base URL + client id)
 * until a minute before its `expires_in`. A 401 from any call drops it, so the next call asks for a fresh one.
 *
 * Booking: billed to the shipper's own account (`ShipmentCharge` 01 Transportation, `BillShipper.AccountNumber`),
 * one `Package` of packaging `02` Customer Supplied Package unless `packaging_code` says otherwise. The service code
 * (`service_code`: 11 UPS Standard, 65 UPS Saver, 07 Express…) is the one your UPS contract gives for Egypt; the
 * spec lists the codes but not which serve a domestic Egyptian lane, so there is no default.
 * Insurance: with `insure`, the declared value goes in `PackageServiceOptions.DeclaredValue` (type EVS by default).
 * Fragile: UPS has no fragile flag; the waybill note leads the goods description (`Shipment.Description`).
 *
 * Cash on delivery: the spec allows shipment-level COD "only for EU origin countries or territories" and
 * package-level COD only US/PR→US/PR, CA→CA and CA→US. A parcel with cash to collect is therefore refused here,
 * before anything is sent, rather than shipped without the cash.
 *
 * Labels: booked as GIF (the Ship API offers GIF, ZPL, EPL, SPL only); getLabel() asks Label Recovery for a PDF.
 *
 * TODO(ups): the "Rating and Shipping COD Supported Countries or Territories" appendix (developer.ups.com/api/reference/
 *            shipping/appendix) isn't in the spec; if UPS confirms COD from Egypt, add `ShipmentServiceOptions.COD`
 *            with the `CODFundsCode` it gives.
 * TODO(ups): webhooks (Track Alert v2) are not wired: the push carries no signature, UPS authenticates it with an OAuth
 *            token it fetches from a token endpoint *you* host (`clientOauth2`, credentials set on developer.ups.com/
 *            update-webhook, not in the spec), and each tracking number needs its own subscription call
 *            (POST /api/track/v2/subscription/standard/package). verifyWebhook() refuses every call meanwhile.
 * TODO(ups): createReturnPickup is not implemented: UPS return services (`ReturnService`: PRL, ERL, RS1/RS3…) are
 *            return labels rather than a pickup from the shopper; pick one with your UPS account manager first.
 */
class UpsProvider extends CarrierProvider
{
    /** The Ship and Void API version the spec documents (`version` path parameter). */
    private const SHIP_VERSION = 'v2409';

    /** Label Recovery: `v1` path version, `SubVersion` 1903 as in the spec's standard example. */
    private const LABEL_VERSION = 'v1';

    private const LABEL_SUBVERSION = '1903';

    /** Our `transactionSrc` header: "an identifier of the client/source application". */
    private const SOURCE = 'laravel-couriers-eg';

    /** Receiver (and sender) country: the package serves the Egyptian market. */
    private const COUNTRY = 'EG';

    public function createShipment(ShipmentRequest $request): BookedShipment
    {
        if ($request->cashOnDelivery->minor > 0) {
            throw CarrierException::refused('ups create: UPS documents cash on delivery only for EU-origin shipments and US/PR/CA packages, not from Egypt (see UpsProvider TODO)');
        }
        $account = $this->setting('account_number');
        $sender = (array) ($this->settings['sender'] ?? []);

        $package = ['Packaging' => ['Code' => $this->optional('packaging_code') ?? '02']];
        if ($request->description !== '') {
            $package['Description'] = mb_substr($request->description, 0, 35);
        }
        $kilograms = $request->weightGrams !== null ? $request->weightGrams / 1000 : $this->optional('default_weight');
        if ($kilograms !== null) {
            $package['PackageWeight'] = ['UnitOfMeasurement' => ['Code' => 'KGS'], 'Weight' => (string) round((float) $kilograms, 1)];
        }
        if ($request->insure && $request->declaredValue->minor > 0) {
            $package['PackageServiceOptions'] = ['DeclaredValue' => [
                'CurrencyCode' => $request->declaredValue->currency,
                'MonetaryValue' => number_format($this->major($request->declaredValue), 2, '.', ''),
            ]];
        }

        $shipTo = [
            'Name' => mb_substr($request->receiverName, 0, 35),
            'AttentionName' => mb_substr($request->receiverName, 0, 35),
            'Phone' => ['Number' => self::phone($request->receiverPhone)],
            'Address' => [
                'AddressLine' => self::addressLines([
                    $request->addressLine,
                    implode(', ', array_filter([$request->building, $request->floor, $request->apartment])),
                    implode(', ', array_filter([$request->area, $request->locality])),
                ]),
                'City' => mb_substr($request->city, 0, 30),
                'CountryCode' => self::COUNTRY,
                'ResidentialAddressIndicator' => '',
            ],
        ];
        if ($request->receiverEmail) {
            $shipTo['EMailAddress'] = mb_substr($request->receiverEmail, 0, 50);
        }

        $shipper = [
            'Name' => mb_substr((string) ($sender['name'] ?? ''), 0, 35),
            'AttentionName' => mb_substr((string) ($sender['name'] ?? ''), 0, 35),
            'ShipperNumber' => $account,
            'Address' => [
                'AddressLine' => self::addressLines([(string) ($sender['address'] ?? ''), (string) ($sender['area'] ?? '')]),
                'City' => mb_substr((string) ($sender['city'] ?? ''), 0, 30),
                'CountryCode' => self::COUNTRY,
            ],
        ];
        if (! empty($sender['phone'])) {
            $shipper['Phone'] = ['Number' => self::phone((string) $sender['phone'])];
        }

        $body = ['ShipmentRequest' => [
            'Request' => ['RequestOption' => 'nonvalidate', 'TransactionReference' => ['CustomerContext' => $request->reference]],
            'Shipment' => [
                'Description' => mb_substr(self::noted($request->waybillNote, $request->description), 0, 50),
                'Shipper' => $shipper,
                'ShipTo' => $shipTo,
                'PaymentInformation' => ['ShipmentCharge' => [['Type' => '01', 'BillShipper' => ['AccountNumber' => $account]]]],
                'Service' => ['Code' => $this->setting('service_code')],
                'ReferenceNumber' => [['Value' => mb_substr($request->reference, 0, 35)]],
                'Package' => [$package],
            ],
            'LabelSpecification' => [
                'LabelImageFormat' => ['Code' => 'GIF'],
                'HTTPUserAgent' => 'Mozilla/4.5',
                'LabelStockSize' => ['Height' => '6', 'Width' => '4'],
            ],
        ]];

        $response = $this->call('create', 'POST', 'api/shipments/'.self::SHIP_VERSION.'/ship', $body);
        $results = $response->json('ShipmentResponse.ShipmentResults');
        $tracking = $results['PackageResults'][0]['TrackingNumber'] ?? $results['PackageResults']['TrackingNumber'] ?? null;
        if ($response->failed() || ! is_array($results) || ! $tracking) {
            throw $this->refusedWithReason($response, 'create');
        }

        return new BookedShipment((string) ($results['ShipmentIdentificationNumber'] ?? $tracking), (string) $tracking);
    }

    /** Label Recovery (POST /api/labels/v1/recovery) in PDF, one of the formats it documents. */
    public function getLabel(string $trackingNumber, ?string $externalId): ShippingLabel
    {
        $response = $this->call('label', 'POST', 'api/labels/'.self::LABEL_VERSION.'/recovery', ['LabelRecoveryRequest' => [
            'Request' => ['SubVersion' => self::LABEL_SUBVERSION, 'TransactionReference' => ['CustomerContext' => $trackingNumber]],
            'LabelSpecification' => ['LabelImageFormat' => ['Code' => 'PDF']],
            'TrackingNumber' => $trackingNumber,
        ]]);
        if ($response->failed()) {
            throw $this->refusedWithReason($response, 'label');
        }
        $results = $response->json('LabelRecoveryResponse.LabelResults');
        $image = $results[0]['LabelImage'] ?? $results['LabelImage'] ?? null;
        $contents = is_array($image) && is_string($image['GraphicImage'] ?? null) ? base64_decode($image['GraphicImage'], true) : false;
        if ($contents === false || $contents === '') {
            throw CarrierException::refused('ups label: Label Recovery returned no LabelImage.GraphicImage');
        }
        $format = strtoupper((string) ($image['LabelImageFormat']['Code'] ?? 'PDF'));

        return new ShippingLabel($contents, $format === 'GIF' ? 'image/gif' : 'application/pdf');
    }

    /** Track API (GET /api/track/v1/details/{inquiryNumber}): the package's `currentStatus.type`, timed by its latest activity. */
    public function track(string $trackingNumber, ?string $externalId): TrackingUpdate
    {
        $response = $this->call('track', 'GET', 'api/track/v1/details/'.rawurlencode($trackingNumber), ['locale' => 'en_US']);
        if ($response->failed()) {
            throw $this->refusedWithReason($response, 'track');
        }
        $package = $response->json('trackResponse.shipment.0.package.0');
        if (! is_array($package)) {
            throw CarrierException::refused('ups track: no package in the tracking response');
        }
        $latest = is_array($package['activity'][0] ?? null) ? $package['activity'][0] : [];
        $status = is_array($package['currentStatus'] ?? null) ? $package['currentStatus'] : (array) ($latest['status'] ?? []);
        $type = (string) ($status['type'] ?? '');
        $note = trim((string) ($status['description'] ?? ''));

        return new TrackingUpdate(
            $trackingNumber, $type, self::mapStatus($type), self::activityTime($latest),
            implode(':', [$trackingNumber, $type, $status['code'] ?? '', $latest['gmtDate'] ?? '', $latest['gmtTime'] ?? '']),
            $note !== '' ? mb_substr($note, 0, 200) : null,
        );
    }

    /** Void Shipment (DELETE /api/shipments/v2409/void/cancel/{shipmentidentificationnumber}): `ResponseStatus.Code` 1 is success. */
    public function cancel(string $trackingNumber, ?string $externalId): void
    {
        $id = $externalId ?: $trackingNumber;
        $response = $this->call('cancel', 'DELETE', 'api/shipments/'.self::SHIP_VERSION.'/void/cancel/'.rawurlencode($id));
        if ($response->failed() || (string) $response->json('VoidShipmentResponse.Response.ResponseStatus.Code') !== '1') {
            throw $this->refusedWithReason($response, 'cancel');
        }
    }

    /** No documented way to verify a Track Alert push on our side (see the TODO): every call is refused. */
    public function verifyWebhook(Request $request): bool
    {
        return false;
    }

    public function parseWebhook(Request $request): array
    {
        return [];
    }

    /**
     * UPS's activity status `type`, the values UPSTrackAlert.yaml lists for `activityStatus.type` (the same "activity
     * status type" the Track API returns in `currentStatus.type`, whose spec gives no list of its own).
     */
    public static function statusMap(): array
    {
        return [
            'M' => TrackingStatus::Created,        // Manifest: label created, not yet with UPS
            'MV' => TrackingStatus::Cancelled,     // Manifest Void
            'I' => TrackingStatus::InTransit,      // On the Way
            'U' => TrackingStatus::InTransit,      // Updated Delivery Date or Time
            'X' => TrackingStatus::DeliveryFailed, // Package Exception
            'D' => TrackingStatus::Delivered,      // Delivery
        ];
    }

    /**
     * One call with the bearer token and the `transId` / `transactionSrc` headers every UPS API takes.
     *
     * @param  array<string, mixed>  $body
     */
    private function call(string $operation, string $method, string $path, array $body = []): Response
    {
        $token = $this->token();
        $response = $this->http->send($this->carrier, $operation, $method, $this->url($path), fn (PendingRequest $r) => $r
            ->withToken($token)
            ->withHeaders(['transId' => str_replace('-', '', (string) Str::uuid()), 'transactionSrc' => self::SOURCE]), $body);
        if ($response->status() === 401) {
            Cache::forget($this->tokenKey());
        }

        return $response;
    }

    /** The OAuth bearer token (POST /security/v1/oauth/token, client credentials), cached until a minute before it expires. */
    private function token(): string
    {
        $cached = Cache::get($key = $this->tokenKey());
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        $response = $this->http->send($this->carrier, 'token', 'POST', $this->url('security/v1/oauth/token'), fn (PendingRequest $r) => $r
            ->withBasicAuth($this->setting('client_id'), $this->setting('client_secret'))
            ->withHeaders(['x-merchant-id' => $this->setting('account_number')]), ['grant_type' => 'client_credentials'], asForm: true);
        $token = (string) $response->json('access_token');
        if ($response->failed() || $token === '') {
            throw $this->refusedWithReason($response, 'token');
        }
        Cache::put($key, $token, now()->addSeconds(max(60, (int) $response->json('expires_in') - 60)));

        return $token;
    }

    private function tokenKey(): string
    {
        return 'couriers-eg:ups:token:'.md5($this->setting('base_url').'|'.$this->setting('client_id'));
    }

    /** UPS's errors come as `response.errors[].message` (ErrorResponse in every spec). */
    private function refusedWithReason(Response $response, string $operation): CarrierException
    {
        $messages = array_filter(array_map(fn ($error) => is_array($error) ? (string) ($error['message'] ?? '') : '', (array) $response->json('response.errors')));

        return $this->refused($response, $operation, $messages !== [] ? implode('; ', $messages) : null);
    }

    /**
     * Digits only, with the country code ahead ("country or territory code, area code, 7 digit number" outside
     * the US): 01000000000 and +201000000000 both become 201000000000.
     */
    private static function phone(string $phone): string
    {
        $digits = (string) preg_replace('/\D+/', '', $phone);
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        } elseif (str_starts_with($digits, '0')) {
            $digits = '2'.$digits;
        }

        return substr($digits, 0, 15);
    }

    /**
     * Up to three non-empty lines of at most 35 characters, as `AddressLine` takes them.
     *
     * @param  list<string|null>  $lines
     * @return list<string>
     */
    private static function addressLines(array $lines): array
    {
        $lines = array_values(array_filter(array_map(fn (?string $line) => mb_substr(trim((string) $line), 0, 35), $lines), fn (string $line) => $line !== ''));

        return array_slice($lines, 0, 3);
    }

    /** @param  array<string, mixed>  $activity  the latest `activity` entry: its GMT date and time, when given */
    private static function activityTime(array $activity): ?CarbonImmutable
    {
        $date = (string) ($activity['gmtDate'] ?? '');
        if (! preg_match('/^\d{8}$/', $date)) {
            return null;
        }
        $time = str_pad((string) ($activity['gmtTime'] ?? '0'), 6, '0', STR_PAD_LEFT);

        return CarbonImmutable::createFromFormat('YmdHis', $date.$time, 'UTC') ?: null;
    }
}
