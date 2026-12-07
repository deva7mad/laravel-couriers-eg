# Laravel Couriers EG

Couriers that deliver in Egypt, behind one Laravel interface: **Bosta, J&T Express, SideUp, Aramex, Mylerz, ShipBlu, DHL Express, UPS, FedEx, Speedaf, iMile, Naqel, Fincart** and more (see [Carrier support](#carrier-support)). Any other courier can be added from config alone, with no PHP.

- **Smart routing**: quote every carrier, skip the ones that can't take the parcel, book the cheapest (or your preferred one), fall back to the next if a booking fails, and rest a carrier that just went down
- **Config-only carriers**: describe a small courier's endpoints, auth, status words and webhook in config, and it works like a built-in one
- **Status learning**: status codes nobody mapped are recorded with a suggested mapping (Arabic and English), for you to confirm with one config line
- **Book, label, track, cancel**, plus customer return pickups where the carrier supports them
- **Webhooks** checked against each carrier's signature or secret, then delivered as a `TrackingUpdated` event
- **Courier pickups** (Bosta): ask the courier to come, then follow the visit
- **Quotes from your contract's rate card**, priced in piastres down to every fee and VAT line, with zones by governorate *and* by town (Arabic or English, however it was typed)
- Every carrier status is mapped through an **explicit table** onto one `TrackingStatus` enum. Codes the carrier's docs don't list map to `Unknown` and are never guessed
- **Safe by default**: the sandbox is used unless `APP_ENV=production`, and every call is logged with credentials and receiver details removed
- English and Arabic labels; Octane-safe

Requires PHP 8.2+ and Laravel 11, 12 or 13.

## Installation

```bash
composer require deva7mad/laravel-couriers-eg
php artisan vendor:publish --tag=couriers-eg-config
```

Each carrier has a `sandbox` and a `production` set of keys, and `<CARRIER>_MODE` chooses which one to use:

```dotenv
BOSTA_MODE=production
BOSTA_PRODUCTION_API_KEY=...
BOSTA_SANDBOX_API_KEY=...
BOSTA_WEBHOOK_SECRET=...

JNT_MODE=sandbox
JNT_SANDBOX_API_ACCOUNT=...
JNT_SANDBOX_PRIVATE_KEY=...
JNT_SANDBOX_CUSTOMER_CODE=...
JNT_SANDBOX_CUSTOMER_PASSWORD=...

SIDEUP_MODE=production
SIDEUP_PRODUCTION_API_TOKEN=...

# where couriers collect from (J&T and Aramex send it with every booking)
COURIERS_EG_SENDER_NAME="My Shop"
COURIERS_EG_SENDER_PHONE=01000000000
```

Default base URLs come from each carrier's public docs. The full list of keys is in `config/couriers-eg.php`.

## Booking a parcel

```php
use Deva7mad\LaravelCouriersEg\Data\ShipmentRequest;
use Deva7mad\LaravelCouriersEg\Enums\Carrier;
use Deva7mad\LaravelCouriersEg\Exceptions\CarrierException;
use Deva7mad\LaravelCouriersEg\Facades\Couriers;
use Deva7mad\LaravelCouriersEg\Money;

$bosta = Couriers::carrier(Carrier::Bosta);   // or Couriers::carrier('bosta')

$booked = $bosta->createShipment(new ShipmentRequest(
    reference: 'ORD-1001',
    receiverName: 'Layla Hassan',
    receiverPhone: '01012345678',
    receiverSecondPhone: null,
    receiverEmail: null,
    addressLine: '12 Nile St',
    building: '4', floor: '2', apartment: '8',
    area: 'Zamalek',
    city: 'Cairo',
    governorate: 'cairo',
    latitude: null, longitude: null,
    description: '2 × Vase',
    pieces: 1,
    cashOnDelivery: Money::of(47500),        // EGP 475.00, in piastres; Money::of(0) when paid online
    declaredValue: Money::of(40000),
    fragile: true,
    waybillNote: 'FRAGILE - HANDLE WITH CARE',
));

$booked->trackingNumber;
$label  = $bosta->getLabel($booked->trackingNumber, $booked->externalId);   // ->contents (PDF bytes) or ->url
$update = $bosta->track($booked->trackingNumber, $booked->externalId);      // ->status is a TrackingStatus
$bosta->cancel($booked->trackingNumber, $booked->externalId);
```

Every operation throws only `CarrierException`. Check `$e->transient` to decide what to do next: `true` means the carrier was down, timed out or rate-limited you, so retrying can help. `false` means the carrier refused, the carrier isn't configured, or the adapter doesn't support that operation yet. `$e->label()` gives a translated message to show an admin.

```php
try {
    $booked = $bosta->createShipment($request);
} catch (CarrierException $e) {
    $e->transient ? $this->release(60) : report($e);
}
```

### Tying log entries to your records

```php
Couriers::withReference($shipment->id, fn () => Couriers::carrier('bosta')->createShipment($request));
```

## Smart routing

The router picks the carrier for a parcel and books it:

```php
$booking = Couriers::router(['bosta', 'sideup', 'jnt'])   // or set couriers-eg.routing.carriers
    ->book($parcel, $request);

$booking->carrier();    // "sideup"
$booking->courier();    // "pdc": aggregators compete courier by courier
$booking->booked;       // BookedShipment
$booking->chosen->quote;
$booking->failures;     // carriers that failed before this one, with why
```

How it decides:

1. **It asks every candidate for a quote.** An aggregator like SideUp answers once per courier.
2. **It rules out what can't take the parcel:** a rate card that says `not_served`, `over_weight` or `no_price`, a carrier your `only()` filter rejects, or a carrier that failed transiently in the last `cooldown_seconds` (300 by default). If every carrier is cooling down, it tries them anyway rather than give up.
3. **It ranks the rest.** `Strategy::Cheapest` (the default) puts the lowest total first; carriers without a rate card can still be booked but come after every priced one. `Strategy::Priority` keeps your order.
4. **It books with the first.** On any `CarrierException` it moves to the next carrier. If nobody can take the parcel it throws `NoCarrierAvailable`, which lists each carrier's reason. That exception is `transient` when an outage was involved, so a queued job can simply retry later.

Shaping the decision:

```php
use Deva7mad\LaravelCouriersEg\Routing\{Candidate, Strategy};

Couriers::router()
    ->strategy(Strategy::Priority)
    ->only(fn (Candidate $c, Parcel $p) => ! ($c->carrier === 'ups' && $p->cashOnDelivery->minor > 0))
    ->candidates($parcel);   // the ranking, without booking: show it on an admin screen

// or your own score: lowest wins, null rules a candidate out
Couriers::router()->strategy(fn (Candidate $c) => $c->quote?->total()?->minor + ($c->carrier === 'bosta' ? 0 : 1500));
```

## Config-only carriers

A small courier whose API is a few JSON endpoints doesn't need PHP. Describe it under `carriers` with `'driver' => 'config'`:

```php
'acme' => [
    'driver' => 'config',
    'mode' => env('ACME_MODE', 'sandbox'),
    'sandbox' => ['base_url' => 'https://sandbox.acme.eg/api'],
    'production' => ['base_url' => 'https://api.acme.eg/api'],
    'auth' => ['type' => 'bearer', 'token' => env('ACME_TOKEN')],     // none | bearer | header | basic | query
    'endpoints' => [
        'create' => [
            'method' => 'POST', 'path' => 'orders',
            'body' => [
                'ref' => '{reference}', 'name' => '{receiverName}', 'phone' => '{receiverPhone}',
                'address' => '{addressLine}, {area}, {city}', 'cod' => '{cashOnDelivery}',   // pounds, a number
                'pickup_phone' => '{sender.phone}',
            ],
            'tracking_number' => 'data.awb', 'external_id' => 'data.id',       // dot paths into the answer
        ],
        'label'  => ['method' => 'GET', 'path' => 'orders/{externalId}/label', 'type' => 'pdf'],   // pdf | url | base64
        'track'  => ['method' => 'GET', 'path' => 'track/{trackingNumber}', 'status' => 'data.status', 'occurred_at' => 'data.at'],
        'cancel' => ['method' => 'POST', 'path' => 'orders/{externalId}/cancel'],
    ],
    'statuses' => ['NEW' => 'created', 'With Courier' => 'picked_up', 'DELIVERED' => 'delivered'],   // case-insensitive
    'webhook' => [
        'secret' => env('ACME_WEBHOOK_SECRET'), 'header' => 'X-Signature', 'scheme' => 'hmac_sha256',  // secret | hmac_sha256 | hmac_sha256_base64
        'items' => 'events', 'tracking_number' => 'awb', 'status' => 'state', 'event_id' => 'id',
    ],
],
```

- **Placeholders:** a value that is exactly one placeholder keeps its type, and a null value drops its key. Every booking field can be used (`{floor}`, `{weightGrams}`, `{cashOnDelivery.minor}`…), as can `{sender.*}`, `{trackingNumber}` and `{externalId}`.
- **Same behaviour as built-in adapters:** calls are logged and scrubbed the same way, 4xx answers become refusals (with `error` naming the message's path), and the sandbox/production rules apply.
- **Missing operations:** an operation without an endpoint throws `notImplemented`.

To price it, give it a zone rate card (below).

## Rate cards for any carrier

Bosta, J&T and SideUp each have their own contract arithmetic. Any other carrier, config-only ones included, can use the common Egyptian contract shape:

```php
'rate_cards' => [
    'acme' => [
        'type' => 'zone',
        'rates' => ['1' => 60, '2' => 80],          // or per kind: ['forward' => [...], 'rto' => [...]]
        'fees' => ['free_kg' => 1, 'extra_kg_fee' => 5, 'max_weight_kg' => 30, 'cod_fixed' => 5,
                   'cod_free_up_to' => 1000, 'cod_percent' => 1, 'insurance_percent' => 1, 'vat_percent' => 14],
        'zones' => ['cairo' => '1', 'giza' => '1', 'damietta' => '2', 'north_sinai' => ''],   // '' = not served
        'city_zones' => [['zone' => '2', 'names' => ['Obour', 'العبور']]],
    ],
],
```

## Status learning

Each adapter's status table comes from its carrier's docs, and codes the docs don't list are never guessed. Real carriers still send codes nobody documented, so the package keeps track of them:

- **It remembers each unknown code**, with how often it was seen, when, and the carrier's own words.
- **It fires `UnknownStatusSeen` the first time a code appears.** Listen to it to alert someone.
- **It suggests a mapping** by reading the carrier's words in English or Arabic ("Out For Delivery", "مرتجع", "تم التسليم"…).

```bash
php artisan couriers:statuses          # the table, plus the config lines to paste
php artisan couriers:statuses --forget
```

Paste the lines you agree with into `status_overrides`. Overrides are checked before any adapter's own table, so they can correct a mapping too:

```php
'status_overrides' => [
    'mylerz' => ['Delivered' => 'delivered', 'Out For Delivery' => 'out_for_delivery'],
],
```

Suggestions are never applied automatically. Set `COURIERS_EG_LEARN_STATUSES=false` to stop recording.

## Tracking

`TrackingStatus` has 13 cases: `created → picked_up → in_transit → out_for_delivery → delivered`, plus `delivery_failed`, `on_hold`, `returning`, `returned`, `damaged`, `cancelled`, `lost` and `unknown`. Helpers: `isTerminal()`, `needsAttention()`, `rank()` (position on the happy path, for ignoring stale updates), `isShownToShopper()` and `label()`.

### Webhooks

Enable the route:

```dotenv
COURIERS_EG_WEBHOOKS=true
```

Then register `https://your-app.test/webhooks/couriers/{carrier}` with the carrier (`bosta`, `jnt`). A push whose signature or secret doesn't match gets a 401. A push that checks out fires one event per update:

```php
use Deva7mad\LaravelCouriersEg\Events\TrackingUpdated;

Event::listen(function (TrackingUpdated $event) {
    // $event->carrier, $event->update->trackingNumber, ->status, ->occurredAt
    // carriers retry pushes: apply each $event->update->eventKey once
});
```

Carriers that don't push (SideUp, Aramex, Mylerz, ShipBlu) are polled with `track()`, for example from a scheduled command.

## Quotes from your rate card

Put your contract's prices under `rate_cards` in the config, in EGP and percent, the way the contract states them. Bosta, J&T and SideUp have a `RateCard`. [`tests/Fixtures/rate_cards.php`](tests/Fixtures/rate_cards.php) shows the full shape for all three.

```php
use Deva7mad\LaravelCouriersEg\Data\Parcel;
use Deva7mad\LaravelCouriersEg\Enums\{Governorate, ParcelSize};

$quotes = Couriers::carrier('bosta')->quote(new Parcel(
    governorate: Governorate::Qalyubia,
    localities: ['العبور'],            // a town priced apart from its governorate
    weightGrams: 1500, weightKnown: true,
    size: ParcelSize::Medium, sizeKnown: true,
    declaredValue: Money::of(40000),
    cashOnDelivery: Money::of(47500),
    insure: true,
));

$quotes[0]->total();   // Money
$quotes[0]->lines;     // ['shipping' => 6500, 'insurance' => 400, 'vat' => 966] (piastres, with the made-up card in tests/Fixtures)
```

SideUp returns one quote per courier it books (PDC, J&T, FedEx, Aramex…). A quote that can't be priced has `available === false` and a `reason`: `not_served`, `over_weight`, `no_price` or `cod_over_limit`.

## Carrier support

Every carrier can quote from a zone rate card. "Contract" means the carrier has its own contract arithmetic.

| | Book | Label | Track | Cancel | Webhook | Return pickup | Courier pickup | Quote |
|---|---|---|---|---|---|---|---|---|
| **Local / regional** | | | | | | | | |
| Bosta | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | contract |
| J&T Express | ✓ | ✓ | ✓ | ✓ | ✓ | | | contract |
| SideUp (aggregator) | ✓ | ✓ (HTML) | ✓ | ✓ | | ✓ | | contract, per courier |
| Fincart (aggregator) | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | | zone |
| Mylerz | ✓ | ✓ | ✓ ¹ | ✓ | | | | zone |
| ShipBlu | ✓ | ✓ | ✓ | | | | | zone |
| Speedaf | ✓ | ✓ | ✓ | ✓ | | | | zone |
| iMile | ✓ | ✓ | ✓ ¹ | ✓ | | | | zone |
| Naqel ³ | ✓ | ✓ | ✓ ¹ | ✓ | | | | zone |
| **Global express** | | | | | | | | |
| DHL Express | ✓ | ✓ ⁴ | ✓ | | | | | zone |
| FedEx | ✓ | at booking ⁵ | ✓ | ✓ | ✓ | | | zone |
| UPS | ✓ ⁶ | ✓ | ✓ | ✓ | | | | zone |
| Aramex | ✓ | ✓ | ✓ | | | | | zone |
| **No public API docs yet** ² | | | | | | | | |
| Turbo, SMSA, R2S, Egypt Post, Khazenly | | | | | | | | zone |

¹ The carrier publishes no full status list. Its statuses read `unknown` until you map them, and `couriers:statuses` collects them for you.
² Every API call throws `notImplemented`. Use `<CARRIER>_BY_HAND=true` and book them by hand, or describe the API as a [config-only carrier](#config-only-carriers) once the carrier sends you its docs. SMSA's docs are inside its merchant portal.
³ Naqel's API is SOAP and its docs are Saudi-centred. Confirm with Naqel that your account can book Egypt-to-Egypt parcels.
⁴ From the booking for 7 days, then DHL's waybill document.
⁵ FedEx can't fetch a label again: keep the `labelUrl` from `createShipment()` within 12 hours.
⁶ No cash on delivery: the UPS docs don't offer it from Egypt.

Not covered yet: Flash Express, Sprint, Rahwan and Yalla Fel Sekka have no public API docs. Logestechs-based couriers each need their own tenant URL.

Each adapter was built only from its carrier's official documentation. Where the docs leave something open, the adapter has a `TODO(<carrier>)` note. Test an adapter in its sandbox before you rely on it.

### Booked by hand

If you have a contract but no API access yet, set `<CARRIER>_BY_HAND=true`. The carrier still quotes from its rate card, and API operations throw `carrier_by_hand`.

## Extending

**Your own settings store.** For example, credentials edited on an admin page and stored encrypted in the database:

```php
use Deva7mad\LaravelCouriersEg\Contracts\CarrierSettings;

$this->app->bind(CarrierSettings::class, MyCarrierSettings::class);
```

**Your own call log.** For example, a table next to your shipments:

```php
use Deva7mad\LaravelCouriersEg\Contracts\CallLogger;
use Deva7mad\LaravelCouriersEg\Logging\CarrierCall;

$this->app->bind(CallLogger::class, fn () => new class implements CallLogger {
    public function log(CarrierCall $call): void
    {
        CarrierApiLog::create($call->toArray());   // already scrubbed of secrets and personal data
    }
});
```

To write calls to a Laravel log channel instead, set `COURIERS_EG_LOG_CHANNEL=stack`.

**Another carrier**, or a replacement for a built-in one:

```php
Couriers::extend('acme', fn (array $settings, CarrierHttp $http, string $name) => new AcmeProvider($settings, $http));
```

Implement `Contracts\ShippingProvider`, or extend `Carriers\CarrierProvider` to get settings, logged HTTP calls and error handling for free.

## Translations

Labels for carriers, statuses, sizes, governorates and errors come in English and Arabic under `couriers-eg::`. To customise them: `php artisan vendor:publish --tag=couriers-eg-lang`.

## Testing

```bash
composer test
```

## License

MIT
