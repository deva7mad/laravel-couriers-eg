<?php

namespace Deva7mad\LaravelCouriersEg\Carriers;

use Deva7mad\LaravelCouriersEg\Data\BookedShipment;
use Deva7mad\LaravelCouriersEg\Data\ShipmentRequest;
use Deva7mad\LaravelCouriersEg\Data\ShippingLabel;
use Deva7mad\LaravelCouriersEg\Data\TrackingUpdate;
use Deva7mad\LaravelCouriersEg\Exceptions\CarrierException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;

/**
 * Aramex Shipping Services API v2, from its official service contracts: the WSDLs at
 * https://ws.aramex.net/ShippingAPI.V2/Shipping/Service_1_0.svc?singleWsdl and …/Tracking/Service_1_0.svc?singleWsdl.
 * Credentials travel in the body (`ClientInfo`), not a header. Field names below are the contract's.
 *
 * Fragile: the contract has no fragile element; the note goes in `Comments` (printed on the waybill) and
 * `DescriptionOfGoods`. Insurance: `Details.InsuranceAmount` when SHIPPING_INSURE is on.
 *
 * TODO(aramex): the PDF manuals on aramex.com (which hold the test URL, the ProductGroup / ProductType /
 *               PaymentType / Services codes, the label ReportID values and the UpdateCode list) refused
 *               automated reading. Send them, or set ARAMEX_* from your account manager.
 * TODO(aramex): we call the JSON endpoints (…/Service_1_0.svc/json/<Operation>); the WSDL is SOAP and the JSON
 *               flavour is confirmed by the routes answering, not by a document. Verify in sandbox.
 * TODO(aramex): no shipment-cancel operation exists in the contract (only CancelPickup / HoldShipments): cancel() throws.
 * TODO(aramex): no webhooks are documented: poll Aramex parcels with track(), and statusMap() stays
 *               empty until the UpdateCode list arrives, so every status is flagged "unknown" for an admin.
 */
class AramexProvider extends CarrierProvider
{
    public function createShipment(ShipmentRequest $request): BookedShipment
    {
        $sender = (array) ($this->settings['sender'] ?? []);
        $cod = $request->cashOnDelivery->minor > 0;
        $money = fn ($m) => ['CurrencyCode' => $m->currency, 'Value' => $this->major($m)];

        $details = array_filter([
            'ActualWeight' => ['Unit' => 'KG', 'Value' => (float) $this->setting('default_weight')],
            'NumberOfPieces' => $request->pieces,
            'DescriptionOfGoods' => mb_substr(self::noted($request->waybillNote, $request->description), 0, 100),
            'GoodsOriginCountry' => 'EG',
            'ProductGroup' => $this->setting('product_group'),
            'ProductType' => $this->setting('product_type'),
            'PaymentType' => $this->setting('payment_type'),
            'CashOnDeliveryAmount' => $cod ? $money($request->cashOnDelivery) : null,
            'Services' => $cod ? $this->setting('services_cod') : null,
            'InsuranceAmount' => $request->insure ? $money($request->declaredValue) : null,
        ], fn ($v) => $v !== null);

        $response = $this->call('create', 'Shipping/Service_1_0.svc/json/CreateShipments', [
            'Transaction' => ['Reference1' => $request->reference],
            'Shipments' => [[
                'Reference1' => $request->reference,
                'Shipper' => [
                    'AccountNumber' => $this->setting('account_number'),
                    'PartyAddress' => ['Line1' => $sender['address'] ?? null, 'City' => $sender['city'] ?? null, 'CountryCode' => 'EG'],
                    'Contact' => ['PersonName' => $sender['name'] ?? null, 'CompanyName' => $sender['name'] ?? null, 'PhoneNumber1' => $sender['phone'] ?? null, 'CellPhone' => $sender['phone'] ?? null],
                ],
                'Consignee' => [
                    'PartyAddress' => array_filter([
                        'Line1' => $request->addressLine, 'Line2' => $request->area, 'City' => $request->city, 'CountryCode' => 'EG',
                        'BuildingNumber' => $request->building, 'Floor' => $request->floor, 'Apartment' => $request->apartment,
                    ]),
                    'Contact' => array_filter(['PersonName' => $request->receiverName, 'CompanyName' => $request->receiverName, 'PhoneNumber1' => $request->receiverPhone, 'CellPhone' => $request->receiverPhone, 'EmailAddress' => $request->receiverEmail]),
                ],
                'ShippingDateTime' => '/Date('.now()->getTimestampMs().')/',
                'Comments' => $request->waybillNote,
                'Details' => $details,
            ]],
        ]);
        $awb = (string) $response->json('Shipments.0.ID');
        if ($awb === '' || $response->json('Shipments.0.HasErrors') === true) {
            throw $this->refused($response, 'create', $response->json('Shipments.0.Notifications.0.Message'));
        }

        return new BookedShipment(null, $awb, $response->json('Shipments.0.ShipmentLabel.LabelURL') ?: null);
    }

    public function getLabel(string $trackingNumber, ?string $externalId): ShippingLabel
    {
        $response = $this->call('label', 'Shipping/Service_1_0.svc/json/PrintLabel', [
            'ShipmentNumber' => $trackingNumber,
            'ProductGroup' => $this->setting('product_group'),
            'OriginEntity' => $this->setting('account_entity'),
            'LabelInfo' => ['ReportID' => (int) $this->setting('label_report_id'), 'ReportType' => 'URL'],
        ]);
        $url = $response->json('ShipmentLabel.LabelURL');
        if (! $url) {
            throw $this->refused($response, 'label');
        }

        return new ShippingLabel(null, url: (string) $url);
    }

    public function track(string $trackingNumber, ?string $externalId): TrackingUpdate
    {
        $response = $this->call('track', 'Tracking/Service_1_0.svc/json/TrackShipments', [
            'Shipments' => [$trackingNumber], 'GetLastTrackingUpdateOnly' => true,
        ]);
        $code = (string) ($response->json('TrackingResults.0.Value.0.UpdateCode') ?? '');

        return new TrackingUpdate($trackingNumber, $code, self::mapStatus($code), note: $response->json('TrackingResults.0.Value.0.UpdateDescription'));
    }

    public function cancel(string $trackingNumber, ?string $externalId): void
    {
        throw CarrierException::notImplemented('aramex', 'cancel');
    }

    public function verifyWebhook(Request $request): bool
    {
        return false;
    }

    public function parseWebhook(Request $request): array
    {
        return [];
    }

    /** TODO(aramex): the UpdateCode list lives in the tracking manual. Empty on purpose: nothing is guessed. */
    public static function statusMap(): array
    {
        return [];
    }

    /** @param  array<string, mixed>  $body */
    private function call(string $operation, string $path, array $body): Response
    {
        $client = array_filter([
            'UserName' => $this->setting('username'),
            'Password' => $this->setting('password'),
            'Version' => $this->optional('version'),
            'AccountNumber' => $this->setting('account_number'),
            'AccountPin' => $this->setting('account_pin'),
            'AccountEntity' => $this->setting('account_entity'),
            'AccountCountryCode' => $this->setting('account_country_code'),
        ]);
        $response = $this->http->send($this->carrier, $operation, 'POST', $this->url($path), fn (PendingRequest $r) => $r, ['ClientInfo' => $client, ...$body]);
        if ($response->failed() || $response->json('HasErrors') === true) {
            throw $this->refused($response, $operation, $response->json('Notifications.0.Message'));
        }

        return $response;
    }
}
