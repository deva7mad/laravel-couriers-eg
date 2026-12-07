<?php

namespace Deva7mad\LaravelCouriersEg\Carriers;

use Deva7mad\LaravelCouriersEg\Data\BookedShipment;
use Deva7mad\LaravelCouriersEg\Data\ShipmentRequest;
use Deva7mad\LaravelCouriersEg\Data\ShippingLabel;
use Deva7mad\LaravelCouriersEg\Data\TrackingUpdate;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;

/**
 * Mylerz, from its official Swagger contract (https://integration.mylerz.net/swagger/docs/v1,
 * "MYLERZ.Integration.Api"). The contract names paths and fields but documents no meanings,
 * examples or value lists, so this adapter sends only fields whose names are unambiguous and
 * reads only what the schemas define.
 *
 * Fragile: the schema has no fragile flag and no insurance field; the fragile note goes in
 * `Special_Notes` and the description, the declared value in `ValueOfGoods`.
 *
 * TODO(mylerz): no sandbox host is documented — set MYLERZ_SANDBOX_BASE_URL from Mylerz.
 * TODO(mylerz): `/token`'s response is typed "string": we read `access_token` and send `Bearer <token>` —
 *               confirm both. Service_Type / Service / Service_Category / Payment_Type values come from
 *               the /api/Lookup endpoints: set MYLERZ_*_SERVICE_TYPE etc. from Mylerz.
 * TODO(mylerz): no status code list is published: statusMap() is empty, so every tracked status is flagged
 *               "unknown" for an admin until Mylerz sends the StatusId list.
 * TODO(mylerz): the webhook payload and how its token is sent are undocumented — no webhook is accepted yet;
 *               poll Mylerz parcels with track().
 * TODO(mylerz): City / Neighborhood codes come from /api/packages/GetCityZoneList — we send names.
 */
class MylerzProvider extends CarrierProvider
{
    private ?string $token = null;

    public function createShipment(ShipmentRequest $request): BookedShipment
    {
        $cod = $request->cashOnDelivery->minor > 0;
        $order = array_filter([
            'Reference' => $request->reference,
            'Description' => mb_substr(self::noted($request->waybillNote, $request->description), 0, 250),
            'Service_Type' => $this->setting('service_type'),
            'Service' => $this->setting('service'),
            'Service_Category' => $this->setting('service_category'),
            'Payment_Type' => $this->setting($cod ? 'payment_type_cod' : 'payment_type_prepaid'),
            'COD_Value' => (string) $this->major($request->cashOnDelivery),
            'ValueOfGoods' => $this->major($request->declaredValue),
            'Customer_Name' => $request->receiverName,
            'Mobile_No' => $request->receiverPhone,
            'Mobile_No2' => $request->receiverSecondPhone,
            'Street' => $request->addressLine,
            'Building_No' => $request->building,
            'Floor_No' => $request->floor,
            'Apartment_No' => $request->apartment,
            'Neighborhood' => $request->area,
            'City' => $request->city,
            'Special_Notes' => $request->waybillNote,
        ], fn ($v) => $v !== null && $v !== '');

        $response = $this->call('create', 'POST', 'api/Orders/AddOrders', [$order]);
        $barcode = (string) $response->json('Value.Packages.0.BarCode');
        if ($barcode === '') {
            throw $this->refused($response, 'create', $response->json('Value.Packages.0.ErrorMessage') ?? $response->json('Value.ErrorMessage'));
        }

        return new BookedShipment((string) ($response->json('Value.Packages.0.packageNo') ?? '') ?: null, $barcode);
    }

    public function getLabel(string $trackingNumber, ?string $externalId): ShippingLabel
    {
        $response = $this->call('label', 'POST', 'api/packages/GetAWB', ['Barcode' => $trackingNumber]);
        $pdf = base64_decode((string) $response->json('Value'), true);
        if ($pdf === false || $pdf === '') {
            throw $this->refused($response, 'label');
        }

        return new ShippingLabel($pdf);
    }

    public function track(string $trackingNumber, ?string $externalId): TrackingUpdate
    {
        $response = $this->call('track', 'GET', 'api/packages/GetPackageStatus', ['AWB' => $trackingNumber]);
        $code = (string) ($response->json('Value.StatusId') ?? '');

        return new TrackingUpdate($trackingNumber, $code ?: (string) $response->json('Value.StatusName'), self::mapStatus($code));
    }

    public function cancel(string $trackingNumber, ?string $externalId): void
    {
        $response = $this->call('cancel', 'POST', 'api/packages/CancelPackage', [['Barcode' => $trackingNumber]]);
        if ($response->json('Value.0.IsChanged') !== true) {
            throw $this->refused($response, 'cancel', $response->json('Value.0.ErrorMessage'));
        }
    }

    public function verifyWebhook(Request $request): bool
    {
        return false; // TODO(mylerz): undocumented payload and token header
    }

    public function parseWebhook(Request $request): array
    {
        return [];
    }

    /** TODO(mylerz): Mylerz publishes no StatusId list. Empty on purpose: nothing is guessed. */
    public static function statusMap(): array
    {
        return [];
    }

    /** @param  array<mixed>  $body */
    private function call(string $operation, string $method, string $path, array $body): Response
    {
        $response = $this->http->send($this->carrier, $operation, $method, $this->url($path),
            fn (PendingRequest $r) => $r->withHeaders(['Authorization' => 'Bearer '.$this->token()]), $body);
        if ($response->failed() || $response->json('IsErrorState') === true) {
            throw $this->refused($response, $operation, $response->json('ErrorDescription'));
        }

        return $response;
    }

    private function token(): string
    {
        if ($this->token !== null) {
            return $this->token;
        }
        $response = $this->http->send($this->carrier, 'token', 'POST', $this->url('token'), fn (PendingRequest $r) => $r, [
            'grant_type' => 'password', 'username' => $this->setting('username'), 'password' => $this->setting('password'),
        ], asForm: true);
        $token = $response->successful() ? $response->json('access_token') : null;
        if (! is_string($token) || $token === '') {
            throw $this->refused($response, 'token', 'no access_token in the token response (see MylerzProvider TODO)');
        }

        return $this->token = $token;
    }
}
