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
use SimpleXMLElement;

/**
 * Naqel Express, from its official "NAQEL API Documentation" (naqelexpress.com/en/sa/pdfs/naqel-api-documentation,
 * linked from naqelexpress.com/en/About/NaqelAPIs) and the SOAP 1.1 samples its own service publishes
 * (infotrack.naqelexpress.com/NaqelAPIServices/NaqelAPI/9.0/XMLShippingService.asmx?op=…), which give the
 * element names and their order. The API is SOAP only: every call posts an envelope in the `http://tempuri.org/`
 * namespace to the .asmx address (`base_url`), authenticated by `ClientInfo` (`ClientID`, API `Password`, API
 * `Version`) inside the body. Credentials come from Naqel (care@naqel.com.sa); nothing is self-service.
 *
 * Booking uses CreateWaybillAlt, which takes the consignee's country / province / city by name: the city codes
 * CreateWaybill wants are in Appendix B, an Excel file the PDF refers to but Naqel does not publish. The docs
 * require sharing your city list with Naqel and waiting for their mapping before CreateWaybillAlt is used.
 * We send "Egypt", the governorate's English name and the shopper's town. The pickup side (`ClientAddress`)
 * still takes Naqel's codes: `sender_country_code` and `sender_city_code`, given by Naqel.
 * BillingType is 5 (cash on delivery, `CODCharge` = amount to collect) or 1 (prepaid, `CODCharge` 0), the two
 * types the doc's text names. `LoadTypeID` depends on the agreement (GetLoadTypeList): the `load_type_id` setting.
 * Insurance: `InsuredValue` is the declared value when the request asks to insure, else 0. `DeclareValue` is
 * for customs only (above 0 it demands a commercial invoice and a currency id), so a domestic parcel sends 0.
 * Fragile and allow-open travel as text in `DeliveryInstruction` (Naqel has no flag for either).
 *
 * Egypt: Naqel's own news (naqelexpress.com/en/latestNews/72) announces an outlet in Nasr City, Cairo, but the
 * API documentation is Saudi-centred (national address, SAR thresholds) and lists no Egyptian cities publicly.
 * Whether your account can book domestic Egypt-to-Egypt parcels is Naqel's to confirm (sales.egypt@naqel.com.sa).
 *
 * Sandbox: Naqel documents no test host; ask Naqel for one before setting the sandbox `base_url`.
 * A SOAP fault comes back as HTTP 500, which CarrierHttp treats as transient: a malformed request is retried.
 *
 * TODO(naqel): Appendix D (event codes) is unpublished, so statusMap() is empty and every tracked event maps to
 *              Unknown (the raw `EventCode` is kept): obtain the Excel appendices from Naqel.
 * TODO(naqel): return pickups (CreateWaybillForASR) need surcharge ids from Appendix G, also unpublished.
 * TODO(naqel): no push / webhook is documented; tracking is polling only.
 */
class NaqelProvider extends CarrierProvider
{
    private const NS = 'http://tempuri.org/';

    /** BillingType (Appendix A, as the doc's text names them) */
    private const BILLING_PREPAID = 1;

    private const BILLING_COD = 5;

    /** The 4x6" label, one of the StickerSize values the service lists. */
    private const DEFAULT_STICKER = 'FourMSixthInches';

    /** For the courier, when the shopper may open the parcel before accepting it. */
    public const ALLOW_OPEN_NOTE = 'ALLOWED TO OPEN BEFORE ACCEPTING - يسمح بفتح الشحنة قبل الاستلام';

    /** CreateWaybillAlt: `Result` carries `WaybillNo` (our tracking number) and `Key`. */
    public function createShipment(ShipmentRequest $request): BookedShipment
    {
        $cod = $this->major($request->cashOnDelivery);
        $province = Governorate::tryFrom((string) $request->governorate)?->label('en') ?? $request->city;
        $address = implode(', ', array_filter([$request->addressLine, $request->building, $request->floor, $request->apartment], fn ($v) => $v !== null && $v !== ''));

        $result = $this->call('create', 'CreateWaybillAlt', ['_ManifestShipmentDetailsAlt' => [
            'ClientInfo' => $this->clientInfo($request),
            'ConsigneeInfoAlt' => [
                'ConsigneeName' => mb_substr($request->receiverName, 0, 200),
                'Email' => $request->receiverEmail,
                'Mobile' => $request->receiverSecondPhone,
                'PhoneNumber' => $request->receiverPhone,
                'Address' => mb_substr($address, 0, 250),
                'Near' => $request->area,
                'CountryName' => 'Egypt',
                'ProvinceName' => $province,
                'CityName' => $request->locality ?: $request->city,
            ],
            'BillingType' => $cod > 0 ? self::BILLING_COD : self::BILLING_PREPAID,
            'PicesCount' => min(99, max(1, $request->pieces)),
            'Weight' => $request->weightGrams ? round($request->weightGrams / 1000, 2) : (float) $this->setting('default_weight'),
            'DeliveryInstruction' => mb_substr(self::noted($request->waybillNote, $request->allowOpen ? self::ALLOW_OPEN_NOTE : '', ' / '), 0, 200),
            'CODCharge' => $cod,
            'LoadTypeID' => (int) $this->setting('load_type_id'),
            'DeclareValue' => 0,
            'GoodDesc' => mb_substr($request->description, 0, 250),
            'Latitude' => $request->latitude,
            'Longitude' => $request->longitude,
            'RefNo' => mb_substr($request->reference, 0, 100),
            'InsuredValue' => $request->insure ? $this->major($request->declaredValue) : 0,
        ]], ['RefNo' => $request->reference]);

        $waybill = (string) $result->WaybillNo;
        if (self::flag($result->HasError) || $waybill === '' || $waybill === '0') {
            throw CarrierException::refused('naqel create: '.mb_substr((string) $result->Message ?: 'no waybill number', 0, 300));
        }
        $key = (string) $result->Key;

        return new BookedShipment($key !== '' && $key !== '0' ? $key : null, $waybill);
    }

    /** GetWaybillSticker: the label as base64 PDF bytes, in the `sticker_size` setting's StickerSize. */
    public function getLabel(string $trackingNumber, ?string $externalId): ShippingLabel
    {
        $result = $this->call('label', 'GetWaybillSticker', [
            'clientInfo' => $this->clientInfo(),
            'WaybillNo' => (int) $trackingNumber,
            'StickerSize' => $this->optional('sticker_size') ?? self::DEFAULT_STICKER,
        ], ['WaybillNo' => $trackingNumber]);

        $pdf = base64_decode(trim((string) $result), true);
        if ($pdf === false || ! str_starts_with($pdf, '%PDF')) {
            throw CarrierException::refused('naqel label: the sticker was not a PDF');
        }

        return new ShippingLabel($pdf);
    }

    /**
     * TraceByWaybillNo: the full history; the latest record (by `Date`) is the status. Its `EventCode` is the
     * raw status (Appendix D, unpublished: see the TODO), its `Activity` the note.
     */
    public function track(string $trackingNumber, ?string $externalId): TrackingUpdate
    {
        $result = $this->call('track', 'TraceByWaybillNo', [
            'ClientInfo' => $this->clientInfo(),
            'WaybillNo' => (int) $trackingNumber,
        ], ['WaybillNo' => $trackingNumber]);

        $latest = null;
        foreach ($result->Tracking as $record) {
            if ($latest === null || strcmp((string) $record->Date, (string) $latest->Date) >= 0) {
                $latest = $record;
            }
        }
        if ($latest === null) {
            return new TrackingUpdate($trackingNumber, '', TrackingStatus::Unknown);
        }
        $code = trim((string) $latest->EventCode);
        $date = trim((string) $latest->Date);
        $note = trim((string) $latest->Activity);

        return new TrackingUpdate(
            $trackingNumber, $code, self::mapStatus($code), self::date($date),
            implode(':', [$trackingNumber, $code, $date]), $note !== '' ? mb_substr($note, 0, 200) : null,
        );
    }

    /** CancelWaybill: only before pickup; `IsCanceled` false carries Naqel's reason in `Message`. */
    public function cancel(string $trackingNumber, ?string $externalId): void
    {
        $result = $this->call('cancel', 'CancelWaybill', [
            '_clientInfo' => $this->clientInfo(),
            'WaybillNo' => (int) $trackingNumber,
            'CancelReason' => 'Cancelled by the merchant',
        ], ['WaybillNo' => $trackingNumber]);

        if (! self::flag($result->IsCanceled)) {
            throw CarrierException::refused('naqel cancel: '.mb_substr((string) $result->Message ?: 'not cancelled', 0, 300));
        }
    }

    /** Naqel documents no push. */
    public function verifyWebhook(Request $request): bool
    {
        return false;
    }

    public function parseWebhook(Request $request): array
    {
        return [];
    }

    /** Empty: the event codes are in Appendix D, which Naqel does not publish (see the TODO). */
    public static function statusMap(): array
    {
        return [];
    }

    /**
     * One SOAP 1.1 call: the envelope posted as text/xml with its SOAPAction, and the `{method}Result` element of
     * the answer (its children read without a namespace prefix). A 4xx or an answer that isn't the expected
     * SOAP response is a refusal, with the fault's text when there is one.
     *
     * @param  array<string, mixed>  $parameters  the operation's elements, in the order the service lists them
     * @param  array<string, mixed>  $logBody  what to log: never the envelope, which carries the password
     */
    private function call(string $operation, string $method, array $parameters, array $logBody): SimpleXMLElement
    {
        $xml = '<?xml version="1.0" encoding="utf-8"?>'
            .'<soap:Envelope xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema" xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">'
            .'<soap:Body><'.$method.' xmlns="'.self::NS.'">'.self::elements($parameters).'</'.$method.'></soap:Body></soap:Envelope>';

        $response = $this->http->send(
            $this->carrier, $operation, 'POST', $this->setting('base_url'),
            fn (PendingRequest $r) => $r->withHeaders(['SOAPAction' => '"'.self::NS.$method.'"'])->withBody($xml, 'text/xml; charset=utf-8'),
            [], false, $logBody,
        );

        $result = $response->successful() ? self::result($response, $method) : null;
        if ($result === null) {
            throw $this->refused($response, $operation, self::fault($response));
        }

        return $result;
    }

    /**
     * ClientInformation: the account, and the pickup place (ClientAddress / ClientContact): the booking's own sender, else the settings' one.
     *
     * @return array<string, mixed>
     */
    private function clientInfo(?ShipmentRequest $request = null): array
    {
        $sender = $request ? $this->senderOf($request) : (array) ($this->settings['sender'] ?? []);

        return [
            'ClientAddress' => [
                'PhoneNumber' => $sender['phone'] ?? null,
                'FirstAddress' => $sender['address'] ?? null,
                'Location' => $sender['area'] ?? null,
                'CountryCode' => $this->setting('sender_country_code'),
                'CityCode' => $this->setting('sender_city_code'),
            ],
            'ClientContact' => [
                'Name' => $sender['name'] ?? null,
                'PhoneNumber' => $sender['phone'] ?? null,
            ],
            'ClientID' => (int) $this->setting('client_id'),
            'Password' => $this->setting('password'),
            'Version' => $this->setting('api_version'),
        ];
    }

    /** @param  array<string, mixed>  $elements  null and '' are left out */
    private static function elements(array $elements): string
    {
        $xml = '';
        foreach ($elements as $name => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $inner = match (true) {
                is_array($value) => self::elements($value),
                is_bool($value) => $value ? 'true' : 'false',
                default => htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8'),
            };
            $xml .= "<{$name}>{$inner}</{$name}>";
        }

        return $xml;
    }

    /** The `{method}Result` element of a SOAP answer, its children in Naqel's namespace; null when the answer isn't one. */
    private static function result(Response $response, string $method): ?SimpleXMLElement
    {
        $xml = self::parse($response->body());
        if ($xml === null) {
            return null;
        }
        $xml->registerXPathNamespace('t', self::NS);
        $found = $xml->xpath("//t:{$method}Response/t:{$method}Result");

        return is_array($found) && $found !== [] ? $found[0] : null;
    }

    /** A SOAP fault's `faultstring`, if the body is one. */
    private static function fault(Response $response): ?string
    {
        $text = self::parse($response->body())?->xpath('//faultstring');

        return is_array($text) && $text !== [] ? trim((string) $text[0]) : null;
    }

    private static function parse(string $body): ?SimpleXMLElement
    {
        if (trim($body) === '') {
            return null;
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($body, SimpleXMLElement::class, LIBXML_NONET);

            return $xml === false ? null : $xml;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** An xsd:dateTime from Naqel, read in the shop's time zone when it carries none. */
    private static function date(string $value): ?CarbonImmutable
    {
        if ($value === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse($value, (string) config('couriers-eg.timezone', 'Africa/Cairo'));
        } catch (\Throwable) {
            return null;
        }
    }

    private static function flag(?SimpleXMLElement $value): bool
    {
        return strtolower(trim((string) $value)) === 'true';
    }
}
