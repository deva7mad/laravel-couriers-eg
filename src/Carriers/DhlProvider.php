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
use Illuminate\Support\Str;

/**
 * DHL Express, from the official MyDHL API OpenAPI spec (developer.dhl.com/api-reference/dhl-express-mydhl-api,
 * dpdhl-express-api-3.4.1.yaml, released 2026-11-01) and DHL's Reference Data workbook published next to it
 * (ExpressReferenceData_3.4.1.zip: product, service and tracking event codes). Auth: HTTP Basic with the MyDHL
 * API username and password; every booking names the DHL Express shipper account (`account_number`).
 *
 * Booking (POST /shipments): a domestic Egypt shipment, shipper (the `sender` settings) and receiver both in EG.
 * Egypt is a city-based country for DHL (no postcodes, reference data `country`), so `postalCode` goes empty and
 * `cityName` is the governorate's English name. The product is `product_code` (default `N`, EXPRESS DOMESTIC);
 * which products an account may book on a lane is answered by GET /products. The waybill note and the description
 * go in `content.description` (70 printable ASCII characters only, so Arabic is transliterated), the order number
 * as a `CU` (consignor) customer reference. Cash on delivery travels as value-added service `KB` and insurance as
 * `II` with the declared value (reference data `serviceCode`): an account or lane without them is refused by DHL,
 * and its reason reaches the admin. DHL has no fragile flag: the note in the description is all the courier sees.
 * No courier visit is requested here (`pickup.isRequested` false): arrange a standing or separate pickup with DHL.
 * `weight` (kg) is the parcel's (ShipmentRequest::weightGrams); the `default_weight` setting stands in when there is none.
 *
 * Label: the transport label comes back base64 PDF in the create response (`documents[]`, typeCode `label`). The
 * API has no endpoint that returns that label again: GET /shipments/{id}/get-image serves only archived documents
 * (`waybill`, invoices). So the label is kept a week from the booking and getLabel() answers with it; after that
 * it falls back to the waybill document by get-image.
 * TODO(dhl): get-image needs the pickup's `pickupYearAndMonth`; the fallback asks for the current month (Cairo),
 *            so a waybill fetched a month after booking misses. Confirm in the test environment that the
 *            waybill document prints usably in place of the transport label.
 * TODO(dhl): cancel. The API documents no way to call off a shipment (only DELETE /pickups/{dispatchConfirmationNumber}
 *            for a booked courier visit); ask DHL Express how a booked but untendered waybill is voided.
 *
 * Tracking: GET /shipments/{id}/tracking, the last of `events[]` (chronological, as in the spec's example).
 * Note the spec: the test environment tracks only DHL's fixed sample waybills, not the ones it books.
 * Webhooks: MyDHL API documents no push of tracking events, so none is accepted.
 */
class DhlProvider extends CarrierProvider
{
    /** Value-added service `KB`, Cash On Delivery (reference data `serviceCode`). */
    private const SERVICE_COD = 'KB';

    /** Value-added service `II`, Shipment Insurance (reference data `serviceCode`). */
    private const SERVICE_INSURANCE = 'II';

    /** How long the label from the create response is kept for getLabel(). */
    private const LABEL_DAYS = 7;

    public function createShipment(ShipmentRequest $request): BookedShipment
    {
        $sender = (array) ($this->settings['sender'] ?? []);
        $body = array_filter([
            'plannedShippingDateAndTime' => $this->plannedShippingDate(),
            'pickup' => ['isRequested' => false],
            'productCode' => $this->optional('product_code') ?? 'N',
            'accounts' => [['typeCode' => 'shipper', 'number' => $this->setting('account_number')]],
            'valueAddedServices' => $this->valueAddedServices($request) ?: null,
            'outputImageProperties' => [
                'encodingFormat' => 'pdf',
                'imageOptions' => [['typeCode' => 'label', 'isRequested' => true], ['typeCode' => 'waybillDoc', 'isRequested' => false]],
            ],
            'customerReferences' => [['value' => mb_substr($request->reference, 0, 35), 'typeCode' => 'CU']],
            'customerDetails' => [
                'shipperDetails' => [
                    'postalAddress' => $this->address(
                        (string) ($sender['address'] ?? ''), $sender['area'] ?? null, null, null,
                        $sender['governorate'] ?? null, (string) ($sender['city'] ?? ''),
                    ),
                    'contactInformation' => array_filter([
                        'phone' => (string) ($sender['phone'] ?? ''),
                        'companyName' => mb_substr((string) ($sender['name'] ?? ''), 0, 100),
                        'fullName' => (string) ($sender['name'] ?? ''),
                    ]),
                    'typeCode' => 'business',
                ],
                'receiverDetails' => [
                    'postalAddress' => $this->address(
                        $request->addressLine,
                        implode(', ', array_filter([$request->building, $request->floor, $request->apartment], fn ($v) => $v !== null && $v !== '')),
                        $request->area, $request->locality, $request->governorate, $request->city,
                    ),
                    'contactInformation' => array_filter([
                        'email' => $request->receiverEmail,
                        'phone' => $request->receiverPhone,
                        'mobilePhone' => $request->receiverSecondPhone,
                        'companyName' => mb_substr($request->receiverName, 0, 100),
                        'fullName' => $request->receiverName,
                    ]),
                    'typeCode' => 'private',
                ],
            ],
            'content' => [
                'packages' => [['weight' => $this->weight($request)]],
                'isCustomsDeclarable' => false,
                'description' => self::ascii(self::noted($request->waybillNote, $request->description), 70),
                'unitOfMeasurement' => 'metric',
            ],
        ], fn ($v) => $v !== null);

        $response = $this->http->send($this->carrier, 'create', 'POST', $this->url('shipments'), $this->auth(...), $body);
        $tracking = (string) $response->json('shipmentTrackingNumber');
        if ($response->failed() || $tracking === '') {
            throw $this->dhlRefused($response, 'create');
        }
        $this->keepLabel($tracking, $response);

        return new BookedShipment(null, $tracking);
    }

    /**
     * The label kept from the booking, else the waybill document from GET /shipments/{id}/get-image (see the
     * class TODO on its month).
     */
    public function getLabel(string $trackingNumber, ?string $externalId): ShippingLabel
    {
        $kept = Cache::get($this->labelKey($trackingNumber));
        if (is_string($kept) && $kept !== '') {
            return new ShippingLabel($kept);
        }

        $response = $this->http->send($this->carrier, 'label', 'GET', $this->url('shipments/'.rawurlencode($trackingNumber).'/get-image'), $this->auth(...), [
            'shipperAccountNumber' => $this->setting('account_number'),
            'typeCode' => 'waybill',
            'pickupYearAndMonth' => now(self::timezone())->format('Y-m'),
            'encodingFormat' => 'pdf',
        ]);
        if ($response->failed()) {
            throw $this->dhlRefused($response, 'label');
        }
        $pdf = self::pdf(collect((array) $response->json('documents'))->first(fn ($d) => is_array($d) && ($d['typeCode'] ?? null) === 'waybill'));
        if ($pdf === null) {
            throw CarrierException::refused('dhl label: get-image carried no waybill PDF');
        }

        return new ShippingLabel($pdf);
    }

    /**
     * The shipment's latest event. A shipment DHL holds no event for yet is reported as created: it was booked,
     * nothing has happened to it. There is no event id: the key is the waybill, the code and its local time.
     */
    public function track(string $trackingNumber, ?string $externalId): TrackingUpdate
    {
        $response = $this->http->send($this->carrier, 'track', 'GET', $this->url('shipments/'.rawurlencode($trackingNumber).'/tracking'), $this->auth(...), [
            'trackingView' => 'all-checkpoints',
            'levelOfDetail' => 'shipment',
        ]);
        if ($response->failed()) {
            throw $this->dhlRefused($response, 'track');
        }
        $events = (array) $response->json('shipments.0.events');
        $last = end($events);
        if (! is_array($last) || ! isset($last['typeCode'])) {
            return new TrackingUpdate($trackingNumber, '', TrackingStatus::Created);
        }
        $code = (string) $last['typeCode'];
        $at = isset($last['date'], $last['time']) ? CarbonImmutable::parse("{$last['date']} {$last['time']}", self::timezone()) : null;

        return new TrackingUpdate(
            $trackingNumber, $code, self::mapStatus($code), $at,
            implode(':', [$trackingNumber, $code, $last['date'] ?? '', $last['time'] ?? '']),
            isset($last['description']) ? mb_substr((string) $last['description'], 0, 200) : null,
        );
    }

    /** See the class TODO: the API has no shipment cancel. */
    public function cancel(string $trackingNumber, ?string $externalId): void
    {
        throw CarrierException::notImplemented('dhl', 'cancel');
    }

    /** MyDHL API documents no tracking push. */
    public function verifyWebhook(Request $request): bool
    {
        return false;
    }

    public function parseWebhook(Request $request): array
    {
        return [];
    }

    /** DHL Express tracking event codes, as listed in the Reference Data workbook (`trackingEventCode`). */
    public static function statusMap(): array
    {
        return [
            'SD' => TrackingStatus::Created,        // Shipment information received
            'MF' => TrackingStatus::Created,        // Manifested
            'EM' => TrackingStatus::Created,        // Electronic data merge
            'PU' => TrackingStatus::PickedUp,       // Shipment pick up
            'SA' => TrackingStatus::PickedUp,       // Shipment acceptance
            'AD' => TrackingStatus::InTransit,      // Agreed delivery
            'AF' => TrackingStatus::InTransit,      // Arrived facility
            'AR' => TrackingStatus::InTransit,      // Arrival in delivery facility
            'BN' => TrackingStatus::InTransit,      // Customer broker notified
            'BR' => TrackingStatus::InTransit,      // Broker release
            'CI' => TrackingStatus::InTransit,      // Facility check-in
            'CR' => TrackingStatus::InTransit,      // Clearance release
            'CU' => TrackingStatus::InTransit,      // Confirm uplift
            'DF' => TrackingStatus::InTransit,      // Depart facility
            'DG' => TrackingStatus::InTransit,      // Accepted dangerous goods
            'DI' => TrackingStatus::InTransit,      // Duty invoice
            'ES' => TrackingStatus::InTransit,      // Entry submitted
            'FD' => TrackingStatus::InTransit,      // Forward destination
            'HN' => TrackingStatus::InTransit,      // Handover
            'HO' => TrackingStatus::InTransit,      // Lodged out of held inventory control
            'IC' => TrackingStatus::InTransit,      // In clearance processing
            'LV' => TrackingStatus::InTransit,      // Load vehicle
            'MC' => TrackingStatus::InTransit,      // Miscode
            'MS' => TrackingStatus::InTransit,      // Mis-sort
            'NA' => TrackingStatus::InTransit,      // Not arrived
            'PL' => TrackingStatus::InTransit,      // Processed at location
            'PW' => TrackingStatus::InTransit,      // Paperwork
            'PY' => TrackingStatus::InTransit,      // Payment
            'RR' => TrackingStatus::InTransit,      // Response received
            'RW' => TrackingStatus::InTransit,      // Weigh & dimension
            'SC' => TrackingStatus::InTransit,      // Service changed
            'SI' => TrackingStatus::InTransit,      // Shipment inspection
            'SM' => TrackingStatus::InTransit,      // Scheduled movement
            'TD' => TrackingStatus::InTransit,      // Transport delay
            'TP' => TrackingStatus::InTransit,      // Forwarded to 3rd party
            'TR' => TrackingStatus::InTransit,      // Record of transfer
            'UV' => TrackingStatus::InTransit,      // Unload vehicle
            'WC' => TrackingStatus::OutForDelivery, // With delivering courier
            'OK' => TrackingStatus::Delivered,      // Delivery
            'BA' => TrackingStatus::DeliveryFailed, // Bad address
            'CA' => TrackingStatus::DeliveryFailed, // Closed on arrival
            'CM' => TrackingStatus::DeliveryFailed, // Customer moved
            'MD' => TrackingStatus::DeliveryFailed, // Missed delivery cycle
            'ND' => TrackingStatus::DeliveryFailed, // Not delivered
            'NH' => TrackingStatus::DeliveryFailed, // Not home
            'RD' => TrackingStatus::DeliveryFailed, // Refused delivery
            'BL' => TrackingStatus::OnHold,         // Bond location
            'CC' => TrackingStatus::OnHold,         // Awaiting consignee collection
            'CD' => TrackingStatus::OnHold,         // Controllable clearance delay
            'DP' => TrackingStatus::OnHold,         // Denied parties
            'HI' => TrackingStatus::OnHold,         // Lodged into held inventory control
            'HP' => TrackingStatus::OnHold,         // Held for payment
            'OH' => TrackingStatus::OnHold,         // On hold
            'SS' => TrackingStatus::OnHold,         // Shipment stopped
            'ST' => TrackingStatus::OnHold,         // Shipment intercept
            'TI' => TrackingStatus::OnHold,         // Trace initiated
            'UD' => TrackingStatus::OnHold,         // Uncontrollable clearance delay
            'RT' => TrackingStatus::Returned,       // Returned to consignor
            'DD' => TrackingStatus::Damaged,        // Delivered damaged
            'DM' => TrackingStatus::Damaged,        // Damaged
            'DS' => TrackingStatus::Lost,           // Destroyed / disposal
            'PD' => TrackingStatus::Unknown,        // Partial delivery: some pieces only, for a person
            'CS' => TrackingStatus::Unknown,        // Closed shipment
            'IA' => TrackingStatus::Unknown,        // Image available: a document, not a movement
            'TT' => TrackingStatus::Unknown,        // Trace terminated
        ];
    }

    /**
     * Cash on delivery (`KB`, collected in cash) and insurance (`II`, the declared value), when the order has them.
     *
     * @return list<array<string, mixed>>
     */
    private function valueAddedServices(ShipmentRequest $request): array
    {
        $services = [];
        if ($request->cashOnDelivery->minor > 0) {
            $services[] = ['serviceCode' => self::SERVICE_COD, 'value' => $this->major($request->cashOnDelivery), 'currency' => $request->cashOnDelivery->currency, 'method' => 'cash'];
        }
        if ($request->insure && $request->declaredValue->minor > 0) {
            $services[] = ['serviceCode' => self::SERVICE_INSURANCE, 'value' => $this->major($request->declaredValue), 'currency' => $request->declaredValue->currency];
        }

        return $services;
    }

    /**
     * An Egyptian address as /shipments takes it: no postcode (Egypt is city-based), the governorate's English
     * name as the city, every line cut to DHL's 45 characters.
     *
     * @return array<string, string>
     */
    private function address(string $line1, ?string $line2, ?string $line3, ?string $county, ?string $governorate, string $city): array
    {
        $cityName = Governorate::tryFrom((string) $governorate)?->label('en') ?? $city;

        return array_filter([
            'postalCode' => '',
            'cityName' => mb_substr($cityName, 0, 45),
            'countryCode' => 'EG',
            'addressLine1' => mb_substr($line1, 0, 45),
            'addressLine2' => $line2 ? mb_substr($line2, 0, 45) : null,
            'addressLine3' => $line3 ? mb_substr($line3, 0, 45) : null,
            'countyName' => $county ? mb_substr($county, 0, 45) : null,
        ], fn ($v) => $v !== null);
    }

    /** The parcel's weight in kg; the `default_weight` setting stands in when there is none. */
    private function weight(ShipmentRequest $request): float
    {
        return $request->weightGrams ? max(0.001, round($request->weightGrams / 1000, 3)) : (float) $this->setting('default_weight');
    }

    /**
     * "2026-12-08T15:00:00 GMT+02:00", the form the spec gives. An hour from now in the shop's time zone: the spec
     * advises against the current time, which may reach DHL already in the past.
     */
    private function plannedShippingDate(): string
    {
        return now(self::timezone())->addHour()->format('Y-m-d\TH:i:s \G\M\TP');
    }

    /** Keeps the transport label from the create response for getLabel(). */
    private function keepLabel(string $tracking, Response $response): void
    {
        $pdf = self::pdf(collect((array) $response->json('documents'))->first(fn ($d) => is_array($d) && ($d['typeCode'] ?? null) === 'label'));
        if ($pdf !== null) {
            Cache::put($this->labelKey($tracking), $pdf, now()->addDays(self::LABEL_DAYS));
        }
    }

    private function labelKey(string $tracking): string
    {
        return 'dhl:label:'.md5($this->setting('base_url')).':'.$tracking;
    }

    /** The PDF one entry of `documents[]` carries (base64), or null. */
    private static function pdf(mixed $document): ?string
    {
        $pdf = is_array($document) && is_string($document['content'] ?? null) ? base64_decode($document['content'], true) : false;

        return $pdf !== false && str_starts_with($pdf, '%PDF') ? $pdf : null;
    }

    /** Printable ASCII only (DHL's rule for `content.description`), Arabic transliterated, never empty. */
    private static function ascii(string $text, int $length): string
    {
        $plain = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^\x20-\x7E]/', '', Str::ascii($text))));

        return substr($plain !== '' ? $plain : 'Goods', 0, $length);
    }

    private static function timezone(): string
    {
        return (string) config('couriers-eg.timezone', 'Africa/Cairo');
    }

    /** DHL's error body: `detail` ("1504: No document images found…") and its `additionalDetails`, for the admin. */
    private function dhlRefused(Response $response, string $operation): CarrierException
    {
        $message = implode(' ', array_filter([
            $response->json('detail'),
            ...array_map(fn ($detail) => is_scalar($detail) ? (string) $detail : '', (array) $response->json('additionalDetails')),
        ], fn ($v) => is_string($v) && $v !== ''));

        return $this->refused($response, $operation, $message !== '' ? $message : null);
    }

    private function auth(PendingRequest $request): PendingRequest
    {
        return $request->withBasicAuth($this->setting('username'), $this->setting('password'));
    }
}
