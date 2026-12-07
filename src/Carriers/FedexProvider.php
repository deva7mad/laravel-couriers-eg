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

/**
 * FedEx, from the FedEx Developer Portal's own OpenAPI files (the JSON behind each catalog page):
 * API Authorization (developer.fedex.com/wirc/json/api_groups/APIAuthorization/APIAuthorization-Resource.json),
 * Ship API (…/Ship/Shipment-Resource.json), Track API (…/Track/TrackingNumbers-Resource.json), the API Reference
 * Guide's tables (…/API_Reference_Guide.json: tracking event codes, service types) and the Advanced Integrated
 * Visibility webhook docs (catalog/shipment-visibility-webhook, with FedEx's webhook-schema.zip and its mock pushes).
 *
 * Auth: OAuth client credentials. POST /oauth/token (form: grant_type=client_credentials, client_id = the project's
 * API key, client_secret = its secret key) answers a bearer `access_token` valid `expires_in` seconds (3600); it is
 * cached per host and API key until a minute before it expires. Every shipment is billed to `account_number`.
 *
 * Booking (POST /ship/v1/shipments): one package in YOUR_PACKAGING, weighed in KG (the parcel's weight, else the
 * `default_weight` setting), paid by the SENDER, from the `sender` address to the receiver in EG. `service_type`
 * (FedEx's enumeration: the API Reference Guide's "MEISA Region Service List") and `pickup_type` (default
 * USE_SCHEDULED_PICKUP) are settings, because which ones an Egyptian account may use is agreed with FedEx. The
 * waybill note and the description go in `itemDescription` (50 characters), our order number in `customerReferences`
 * (CUSTOMER_REFERENCE), the declared value in `declaredValue` when the parcel is insured, and cash to collect as
 * the shipment-level COD special service (`shipmentCODDetail.codCollectionAmount`, `codCollectionType` CASH).
 * Fragile and allow-open have no FedEx field: they travel in the item description.
 *
 * Label: asked as URL_ONLY (a PDF on `label_stock_type`, default PAPER_4X6), whose URL "will be active for 12 hours":
 * it comes back as BookedShipment::$labelUrl for your app to keep a copy of.
 * TODO(fedex): the Ship API documents no call that returns a label again after booking, so getLabel() throws
 *              notImplemented; keep the copy taken from the booking's labelUrl.
 * TODO(fedex): a customer return pickup (FedEx's Ground Call Tag / Express Tag, POST /ship/v1/shipments/tag) is
 *              documented for US shipments only; createReturnPickup() keeps the default refusal.
 * TODO(fedex): whether COD (the docs' example is intra-India) and `customsClearanceDetail` (described as "required
 *              for International and intra-country Shipments", absent from the intra-UAE example) apply inside
 *              Egypt isn't stated: confirm with FedEx on a sandbox booking.
 *
 * Webhook (Advanced Integrated Visibility): FedEx signs each push with HMAC SHA256 of the raw body keyed with the
 * security token set when registering the URL (`webhook_secret`), sent in `fdx-signature`. The validation page's
 * code sample Base64-encodes the digest while its prose speaks of hex, so both encodings are accepted.
 */
class FedexProvider extends CarrierProvider
{
    /** A token is dropped from the cache this many seconds before FedEx says it expires. */
    private const TOKEN_MARGIN = 60;

    public function createShipment(ShipmentRequest $request): BookedShipment
    {
        $sender = (array) ($this->settings['sender'] ?? []);
        $weightKg = $request->weightGrams ? round($request->weightGrams / 1000, 2) : (float) $this->setting('default_weight');
        $flags = array_filter([$request->fragile ? 'FRAGILE' : '', $request->allowOpen ? 'OPEN BEFORE ACCEPTING' : '', trim($request->waybillNote)]);
        $package = array_filter([
            'weight' => ['units' => 'KG', 'value' => $weightKg],
            'itemDescription' => mb_substr(self::noted(implode(' / ', array_unique($flags)), $request->description), 0, 50),
            'customerReferences' => [['customerReferenceType' => 'CUSTOMER_REFERENCE', 'value' => $request->reference]],
            'declaredValue' => $request->insure ? ['amount' => $this->major($request->declaredValue), 'currency' => $request->declaredValue->currency] : null,
        ], fn ($v) => $v !== null && $v !== '');

        $shipment = array_filter([
            'shipper' => [
                'contact' => array_filter(['personName' => mb_substr((string) ($sender['name'] ?? ''), 0, 35), 'phoneNumber' => (string) ($sender['phone'] ?? '')]),
                'address' => [
                    'streetLines' => self::streetLines([(string) ($sender['address'] ?? ''), (string) ($sender['area'] ?? '')]),
                    'city' => mb_substr((string) ($sender['city'] ?? ''), 0, 35),
                    'countryCode' => 'EG',
                ],
            ],
            'recipients' => [[
                'contact' => array_filter([
                    'personName' => mb_substr($request->receiverName, 0, 35),
                    'phoneNumber' => $request->receiverPhone,
                    'emailAddress' => $request->receiverEmail,
                ]),
                'address' => [
                    'streetLines' => self::streetLines([
                        $request->addressLine,
                        implode(', ', array_filter([
                            $request->building ? "Bldg {$request->building}" : null,
                            $request->floor ? "Floor {$request->floor}" : null,
                            $request->apartment ? "Apt {$request->apartment}" : null,
                        ])),
                        (string) $request->area,
                    ]),
                    'city' => mb_substr($request->locality ?: $request->city, 0, 35),
                    'countryCode' => 'EG',
                ],
            ]],
            'serviceType' => $this->setting('service_type'),
            'packagingType' => 'YOUR_PACKAGING',
            'pickupType' => $this->optional('pickup_type') ?? 'USE_SCHEDULED_PICKUP',
            'shippingChargesPayment' => ['paymentType' => 'SENDER'],
            'shipmentSpecialServices' => $request->cashOnDelivery->minor > 0 ? [
                'specialServiceTypes' => ['COD'],
                'shipmentCODDetail' => [
                    'codCollectionAmount' => ['amount' => $this->major($request->cashOnDelivery), 'currency' => $request->cashOnDelivery->currency],
                    'codCollectionType' => 'CASH',
                ],
            ] : null,
            'labelSpecification' => ['imageType' => 'PDF', 'labelStockType' => $this->optional('label_stock_type') ?? 'PAPER_4X6'],
            'requestedPackageLineItems' => [$package],
        ], fn ($v) => $v !== null);

        $response = $this->http->send($this->carrier, 'create', 'POST', $this->url('ship/v1/shipments'), $this->auth(...), [
            'labelResponseOptions' => 'URL_ONLY',
            'requestedShipment' => $shipment,
            'accountNumber' => ['value' => $this->setting('account_number')],
        ]);
        $booked = $response->json('output.transactionShipments.0');
        $tracking = is_array($booked) ? ($booked['masterTrackingNumber'] ?? $booked['pieceResponses'][0]['trackingNumber'] ?? null) : null;
        if ($response->failed() || ! $tracking) {
            throw $this->failed($response, 'create');
        }
        $label = $booked['pieceResponses'][0]['packageDocuments'][0]['url'] ?? $booked['shipmentDocuments'][0]['url'] ?? null;

        return new BookedShipment(null, (string) $tracking, $label ? (string) $label : null);
    }

    public function getLabel(string $trackingNumber, ?string $externalId): ShippingLabel
    {
        throw CarrierException::notImplemented('fedex', 'getLabel');
    }

    /** POST /track/v1/trackingnumbers: the package's `latestStatusDetail.code` (a FedEx tracking event code). */
    public function track(string $trackingNumber, ?string $externalId): TrackingUpdate
    {
        $response = $this->http->send($this->carrier, 'track', 'POST', $this->url('track/v1/trackingnumbers'), $this->auth(...), [
            'trackingInfo' => [['trackingNumberInfo' => ['trackingNumber' => $trackingNumber]]],
            'includeDetailedScans' => false,
        ]);
        if ($response->failed()) {
            throw $this->failed($response, 'track');
        }
        $result = (array) $response->json('output.completeTrackResults.0.trackResults.0');
        if (isset($result['error']['message']) || ! isset($result['latestStatusDetail']['code'])) {
            throw CarrierException::refused('fedex track: '.mb_substr((string) ($result['error']['message'] ?? 'no status in the answer'), 0, 300));
        }
        $code = (string) $result['latestStatusDetail']['code'];
        $note = $result['latestStatusDetail']['description'] ?? null;

        return new TrackingUpdate($trackingNumber, $code, self::mapStatus($code), note: $note ? mb_substr((string) $note, 0, 200) : null);
    }

    /** PUT /ship/v1/shipments/cancel, every package of the shipment (DELETE_ALL_PACKAGES). */
    public function cancel(string $trackingNumber, ?string $externalId): void
    {
        $response = $this->http->send($this->carrier, 'cancel', 'PUT', $this->url('ship/v1/shipments/cancel'), $this->auth(...), [
            'accountNumber' => ['value' => $this->setting('account_number')],
            'trackingNumber' => $trackingNumber,
            'senderCountryCode' => 'EG',
            'deletionControl' => 'DELETE_ALL_PACKAGES',
        ]);
        if ($response->failed()) {
            throw $this->failed($response, 'cancel');
        }
        if ($response->json('output.cancelledShipment') !== true) {
            throw CarrierException::refused('fedex cancel: '.mb_substr((string) ($response->json('output.message') ?? 'not cancelled'), 0, 300));
        }
    }

    /**
     * `fdx-signature`: HMAC SHA256 of the raw body keyed with the security token (`webhook_secret`), Base64 in the
     * docs' code sample, hex in their prose. No secret configured means every call is refused.
     */
    public function verifyWebhook(Request $request): bool
    {
        $secret = $this->optional('webhook_secret');
        $signature = trim((string) $request->header('fdx-signature'));
        if ($secret === null || $signature === '') {
            return false;
        }
        $digest = hash_hmac('sha256', $request->getContent(), $secret, true);

        return hash_equals(base64_encode($digest), $signature) || hash_equals(bin2hex($digest), strtolower($signature));
    }

    /**
     * One push carries the newest `scanEvent` and the package in `trackResult`. There is no event id: the key is the
     * tracking number, the event code and FedEx's `eventCreateTime`, which together identify one scan.
     */
    public function parseWebhook(Request $request): array
    {
        $tracking = (string) $request->input('trackResult.trackingInfo.currentTrackingInfo.trackingNumber');
        $code = (string) $request->input('scanEvent.eventCode');
        if ($tracking === '' || $code === '') {
            return [];
        }
        $time = (string) $request->input('scanEvent.eventCreateTime');
        try {
            $at = $time !== '' ? CarbonImmutable::parse($time) : null;
        } catch (\Throwable) {
            $at = null;
        }
        $note = $request->input('scanEvent.eventReasonDescription') ?: $request->input('scanEvent.eventDescription');

        return [new TrackingUpdate(
            $tracking, $code, self::mapStatus($code), $at,
            implode(':', [$tracking, $code, $time]),
            $note ? mb_substr((string) $note, 0, 200) : null,
        )];
    }

    /**
     * FedEx's tracking event codes, as the API Reference Guide lists them ("Tracking Event Codes for Basic Integrated
     * Visibility API" and "Status Code and Statuses for Webhook Tracking Events"). Codes that only report a changed
     * estimate (US, AE, AO, DY), a return label link (LC, RD, RG, RP) or a customer's delivery request (RR, RM, RC,
     * HA, RT, RA, PR, AS) don't say where the parcel is: they are left out on purpose and read as Unknown.
     */
    public static function statusMap(): array
    {
        return [
            'OC' => TrackingStatus::Created,        // Shipment information sent to FedEx
            'DS' => TrackingStatus::Created,        // Vehicle dispatched (for the pickup)
            'PD' => TrackingStatus::Created,        // Pickup delayed
            'DO' => TrackingStatus::PickedUp,       // Dropped off
            'PU' => TrackingStatus::PickedUp,       // Picked up
            'IP' => TrackingStatus::PickedUp,       // In FedEx possession
            'IT' => TrackingStatus::InTransit,      // In transit / On the way
            'AF' => TrackingStatus::InTransit,      // At local FedEx facility
            'AR' => TrackingStatus::InTransit,      // Arrived at FedEx hub / location / destination sort facility
            'DP' => TrackingStatus::InTransit,      // Departed FedEx hub / Left FedEx origin facility
            'TR' => TrackingStatus::InTransit,      // Enroute to delivery / Transfer
            'DR' => TrackingStatus::InTransit,      // Vehicle furnished but not used
            'PM' => TrackingStatus::InTransit,      // In progress
            'MD' => TrackingStatus::InTransit,      // Manifest data
            'CH' => TrackingStatus::InTransit,      // Location changed
            'AC' => TrackingStatus::InTransit,      // At Canada Post facility
            'OX' => TrackingStatus::InTransit,      // Shipment information sent to USPS
            'IN' => TrackingStatus::InTransit,      // On-demand care completed
            'CC' => TrackingStatus::InTransit,      // International shipment release / Cleared customs
            'CP' => TrackingStatus::InTransit,      // Clearance in progress
            'EA' => TrackingStatus::InTransit,      // Export approved
            'CD' => TrackingStatus::OnHold,         // Clearance delay
            'HP' => TrackingStatus::OnHold,         // Ready for pickup (Hold at Location)
            'DD' => TrackingStatus::OnHold,         // Delivery delay
            'SE' => TrackingStatus::OnHold,         // Shipment exception
            'OD' => TrackingStatus::OutForDelivery, // On FedEx vehicle for delivery / Out for delivery
            'DE' => TrackingStatus::DeliveryFailed, // Delivery exception
            'DL' => TrackingStatus::Delivered,
            'RS' => TrackingStatus::Returning,      // Returning package to shipper
            'CA' => TrackingStatus::Cancelled,      // Shipment cancelled by sender
        ];
    }

    /** A 4xx (or a 200 without a shipment): FedEx's own first error message goes to the admin. */
    private function failed(Response $response, string $operation): CarrierException
    {
        $message = $response->json('errors.0.message') ?? $response->json('output.alerts.0.message');

        return $this->refused($response, $operation, $message !== null ? (string) $message : null);
    }

    /**
     * Up to three address lines of 35 characters (FedEx ignores more lines), broken between words.
     *
     * @param  list<string>  $parts
     * @return list<string>
     */
    private static function streetLines(array $parts): array
    {
        $lines = [];
        foreach ($parts as $part) {
            $line = '';
            foreach (preg_split('/\s+/u', trim($part), -1, PREG_SPLIT_NO_EMPTY) as $word) {
                $candidate = $line === '' ? $word : "{$line} {$word}";
                if (mb_strlen($candidate) <= 35) {
                    $line = $candidate;

                    continue;
                }
                if ($line !== '') {
                    $lines[] = $line;
                }
                $line = mb_substr($word, 0, 35);
            }
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return array_slice($lines, 0, 3);
    }

    /** The bearer token (POST /oauth/token), cached per host and API key until shortly before it expires. */
    private function token(): string
    {
        $key = 'fedex:token:'.md5($this->setting('base_url').$this->setting('client_id'));
        $cached = Cache::get($key);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        $response = $this->http->send($this->carrier, 'token', 'POST', $this->url('oauth/token'), fn (PendingRequest $r) => $r, [
            'grant_type' => 'client_credentials',
            'client_id' => $this->setting('client_id'),
            'client_secret' => $this->setting('client_secret'),
        ], asForm: true);
        $token = $response->json('access_token');
        if ($response->failed() || ! is_string($token) || $token === '') {
            throw $this->failed($response, 'token');
        }
        $ttl = (int) ($response->json('expires_in') ?? 3600) - self::TOKEN_MARGIN;
        if ($ttl > 0) {
            Cache::put($key, $token, now()->addSeconds($ttl));
        }

        return $token;
    }

    private function auth(PendingRequest $request): PendingRequest
    {
        return $request->withToken($this->token());
    }
}
