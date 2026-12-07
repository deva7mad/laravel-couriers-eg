<?php

namespace Deva7mad\LaravelCouriersEg\Carriers;

use Deva7mad\LaravelCouriersEg\Data\BookedShipment;
use Deva7mad\LaravelCouriersEg\Data\ShipmentRequest;
use Deva7mad\LaravelCouriersEg\Data\ShippingLabel;
use Deva7mad\LaravelCouriersEg\Data\TrackingUpdate;
use Deva7mad\LaravelCouriersEg\Exceptions\CarrierException;
use Illuminate\Http\Request;

/**
 * SMSA Express (smsaexpress.com; operates in Egypt as well as Saudi Arabia).
 *
 * TODO(smsa): not built yet: SMSA's current API is documented only behind a merchant login. Checked 2026-12-07:
 *   - The current REST "SMSA eCommerce API" (host ecomapis.smsaexpress.com, which answers 401 without a key) is
 *     documented inside the merchant portal ecom.smsaexpress.com, under Documentation → API Docs, next to the
 *     account's Test and Production API keys (the Test key "doesn't issue real shipping labels"). The portal
 *     needs an SMSA account; no public copy, OpenAPI file or developer site exists (the swagger paths answer 404).
 *   - The older SOAP service SECOM (https://track.smsaexpress.com/SeCom/SMSAwebService.asmx, WSDL at ?WSDL) is
 *     public, but only as its machine description: element names and types (addShip, getPDF, getStatus,
 *     cancelShipment… with a `passKey`), with no meaning for the values. It does not say which fields are
 *     required, the `shipType` codes, the `sentDate` format, how a refusal comes back in the string result, or
 *     which statuses getStatus can answer, so a booking or a status mapping built on it would be guesswork.
 * Every operation throws until the REST docs are in hand; choose another carrier for SMSA stores meanwhile.
 * Needed from SMSA (the account manager, or the portal's Documentation → API Docs once an Egypt account exists):
 *   - the REST API reference: base URLs for test and production, how requests authenticate
 *   - B2C shipment creation fields (receiver country EG, city naming, COD and its currency, declared value,
 *     weight, pieces, any fragile flag or insurance option) and the response holding the AWB
 *   - the label / AWB print endpoint and its format
 *   - the tracking endpoint and the authoritative list of status codes
 *   - the cancel endpoint (if any)
 *   - the C2B / return pickup endpoint, if Egypt accounts have it
 *   - push notifications: registration, payload and how they are authenticated
 * (Third-party SMSA plugins for Odoo, Zid, Salla and WooCommerce exist but are not documentation and are not relied on here.)
 */
class SmsaProvider extends CarrierProvider
{
    public function createShipment(ShipmentRequest $request): BookedShipment
    {
        throw CarrierException::notImplemented('smsa', 'createShipment');
    }

    public function getLabel(string $trackingNumber, ?string $externalId): ShippingLabel
    {
        throw CarrierException::notImplemented('smsa', 'getLabel');
    }

    public function track(string $trackingNumber, ?string $externalId): TrackingUpdate
    {
        throw CarrierException::notImplemented('smsa', 'track');
    }

    public function cancel(string $trackingNumber, ?string $externalId): void
    {
        throw CarrierException::notImplemented('smsa', 'cancel');
    }

    public function verifyWebhook(Request $request): bool
    {
        return false;
    }

    public function parseWebhook(Request $request): array
    {
        return [];
    }

    public static function statusMap(): array
    {
        return [];
    }
}
