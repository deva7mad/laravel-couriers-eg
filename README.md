<p align="center">
  <img src="art/banner.svg?v=2" alt="Laravel Couriers EG: every courier that delivers in Egypt, behind one interface" width="100%">
</p>

<p align="center">
  <a href="https://packagist.org/packages/deva7mad/laravel-couriers-eg"><img src="https://img.shields.io/packagist/v/deva7mad/laravel-couriers-eg?style=flat-square&label=packagist&color=ff7a45" alt="Latest version"></a>
  <a href="https://packagist.org/packages/deva7mad/laravel-couriers-eg"><img src="https://img.shields.io/packagist/dt/deva7mad/laravel-couriers-eg?style=flat-square&color=132f4c" alt="Total downloads"></a>
  <a href="https://github.com/deva7mad/laravel-couriers-eg/actions/workflows/tests.yml"><img src="https://img.shields.io/github/actions/workflow/status/deva7mad/laravel-couriers-eg/tests.yml?branch=main&style=flat-square&label=tests" alt="Tests"></a>
  <img src="https://img.shields.io/packagist/dependency-v/deva7mad/laravel-couriers-eg/php?style=flat-square&color=777bb4" alt="PHP version">
  <img src="https://img.shields.io/badge/laravel-11%20%7C%2012%20%7C%2013-ff2d20?style=flat-square" alt="Laravel 11, 12, 13">
  <a href="LICENSE"><img src="https://img.shields.io/packagist/l/deva7mad/laravel-couriers-eg?style=flat-square&color=0b7a4b" alt="License"></a>
</p>

<p align="center">
  <b>Book, label, track and cancel parcels with 13 couriers through one API,</b><br>
  let the router pick the cheapest one that can deliver, and add any other courier from config alone.
</p>

<p align="center">
  <a href="#-quick-start">Quick start</a> ·
  <a href="#-smart-routing">Smart routing</a> ·
  <a href="#-config-only-carriers">Config-only carriers</a> ·
  <a href="#-status-learning">Status learning</a> ·
  <a href="#-carriers">Carriers</a> ·
  <a href="#-extending">Extending</a> ·
  <a href="#-questions-and-ideas">Questions</a>
</p>

---

## ✨ Highlights

<table>
  <tr>
    <td width="33%" valign="top">
      <h3>🧭 Smart routing</h3>
      Quotes every carrier, skips the ones that can't take the parcel, books the cheapest, and falls back to the next one when a booking fails. A carrier that just went down sits out a cooldown.
    </td>
    <td width="33%" valign="top">
      <h3>🧩 Config-only carriers</h3>
      A small courier with a few JSON endpoints? Describe its endpoints, auth, status words and webhook in config. It works like a built-in carrier, with no PHP.
    </td>
    <td width="33%" valign="top">
      <h3>🧠 Status learning</h3>
      Status codes nobody mapped are recorded with a suggested mapping read from the carrier's own words, in English or Arabic. You confirm it with one config line.
    </td>
  </tr>
  <tr>
    <td valign="top">
      <h3>💰 Real rate cards</h3>
      Quotes from your contract, priced in piastres down to every fee and VAT line. Zones by governorate <i>and</i> by town, however it was typed: "El Obour City" and "مدينة العبور" match.
    </td>
    <td valign="top">
      <h3>🔏 Signed webhooks</h3>
      Each carrier's signature or secret is checked before anything is parsed, then every update fires a <code>TrackingUpdated</code> event with an idempotency key.
    </td>
    <td valign="top">
      <h3>🛡️ Safe by default</h3>
      Production APIs are called only when <code>APP_ENV=production</code>. Every call is logged with keys, passwords, names, phones and addresses redacted. Octane-safe.
    </td>
  </tr>
</table>

Every carrier status maps through an explicit table onto one `TrackingStatus` enum. Codes a carrier's docs don't list become `unknown`; they're never guessed. Labels ship in English and Arabic.

## 🚀 Quick start

```bash
composer require deva7mad/laravel-couriers-eg
php artisan vendor:publish --tag=couriers-eg-config
```

Each carrier has a `sandbox` and a `production` set of keys; `<CARRIER>_MODE` picks one.

```dotenv
BOSTA_MODE=production
BOSTA_PRODUCTION_API_KEY=...
BOSTA_SANDBOX_API_KEY=...

# where couriers collect your parcels
COURIERS_EG_SENDER_NAME="My Shop"
COURIERS_EG_SENDER_PHONE=01000000000
```

Book a parcel:

```php
use Deva7mad\LaravelCouriersEg\Data\ShipmentRequest;
use Deva7mad\LaravelCouriersEg\Facades\Couriers;
use Deva7mad\LaravelCouriersEg\Money;

$bosta = Couriers::carrier('bosta');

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
    cashOnDelivery: Money::of(47500),   // EGP 475.00: money is always in piastres
    declaredValue: Money::of(40000),
    fragile: true,
    waybillNote: 'FRAGILE - HANDLE WITH CARE',
));

$label  = $bosta->getLabel($booked->trackingNumber, $booked->externalId);   // PDF bytes or a link
$update = $bosta->track($booked->trackingNumber, $booked->externalId);      // ->status is a TrackingStatus
$bosta->cancel($booked->trackingNumber, $booked->externalId);
```

> [!TIP]
> Every operation throws only `CarrierException`. `$e->transient` tells you whether retrying can help (the carrier was down, timed out or rate-limited you), and `$e->label()` gives an admin-ready message in the app's language.
>
> ```php
> try {
>     $booked = $bosta->createShipment($request);
> } catch (CarrierException $e) {
>     $e->transient ? $this->release(60) : report($e);
> }
> ```

## 🧭 Smart routing

Let the router choose:

```php
$booking = Couriers::router(['bosta', 'sideup', 'jnt'])->book($parcel, $request);

$booking->carrier();     // "sideup"
$booking->courier();     // "pdc": aggregators compete courier by courier
$booking->booked;        // the BookedShipment
$booking->failures;      // who failed before it, and why
```

```mermaid
flowchart LR
    A[Parcel] --> B[Quote every carrier]
    B --> C{Can it take<br/>the parcel?}
    C -- not served · over weight<br/>no price · cooling down --> X[Ruled out]
    C -- yes --> D[Rank: cheapest first]
    D --> E[Book with the best]
    E -- CarrierException --> F[Next carrier]
    F --> E
    E -- booked --> G[RoutedBooking]
    F -- nobody left --> H[NoCarrierAvailable]
```

- **Ruled out:** a rate card that says `not_served`, `over_weight` or `no_price`, your own `only()` filter, or a carrier that failed transiently in the last 300 seconds. If every carrier is cooling down, they're tried anyway.
- **Ranked:** `Strategy::Cheapest` (the default), `Strategy::Priority` (your order), or your own score.
- **Gave up:** `NoCarrierAvailable` lists each carrier's reason and is `transient` when an outage was involved, so a queued job can retry later.

```php
use Deva7mad\LaravelCouriersEg\Routing\{Candidate, Strategy};

// no UPS for cash on delivery; show the ranking on an admin screen without booking
Couriers::router()
    ->only(fn (Candidate $c, Parcel $p) => ! ($c->carrier === 'ups' && $p->cashOnDelivery->minor > 0))
    ->candidates($parcel);

// prefer Bosta unless another carrier is at least EGP 15 cheaper
Couriers::router()->strategy(fn (Candidate $c) => $c->quote?->total()?->minor + ($c->carrier === 'bosta' ? 0 : 1500));
```

## 🧩 Config-only carriers

Give a courier `'driver' => 'config'` and describe its API:

<details>
<summary><b>Full example: a courier with four endpoints and a signed webhook</b></summary>

```php
// config/couriers-eg.php → 'carriers'
'acme' => [
    'driver' => 'config',
    'mode' => env('ACME_MODE', 'sandbox'),
    'sandbox' => ['base_url' => 'https://sandbox.acme.eg/api'],
    'production' => ['base_url' => 'https://api.acme.eg/api'],
    'auth' => ['type' => 'bearer', 'token' => env('ACME_TOKEN')],   // none | bearer | header | basic | query
    'endpoints' => [
        'create' => [
            'method' => 'POST', 'path' => 'orders',
            'body' => [
                'ref' => '{reference}', 'name' => '{receiverName}', 'phone' => '{receiverPhone}',
                'address' => '{addressLine}, {area}, {city}', 'cod' => '{cashOnDelivery}',
                'pickup_phone' => '{sender.phone}',
            ],
            'tracking_number' => 'data.awb', 'external_id' => 'data.id',   // dot paths into the answer
        ],
        'label'  => ['method' => 'GET', 'path' => 'orders/{externalId}/label', 'type' => 'pdf'],   // pdf | url | base64
        'track'  => ['method' => 'GET', 'path' => 'track/{trackingNumber}', 'status' => 'data.status', 'occurred_at' => 'data.at'],
        'cancel' => ['method' => 'POST', 'path' => 'orders/{externalId}/cancel'],
    ],
    'statuses' => ['NEW' => 'created', 'With Courier' => 'picked_up', 'DELIVERED' => 'delivered'],
    'webhook' => [
        'secret' => env('ACME_WEBHOOK_SECRET'), 'header' => 'X-Signature',
        'scheme' => 'hmac_sha256',   // secret | hmac_sha256 | hmac_sha256_base64
        'items' => 'events', 'tracking_number' => 'awb', 'status' => 'state', 'event_id' => 'id',
    ],
],
```

</details>

- **Templates:** every booking field is a placeholder (`{floor}`, `{weightGrams}`, `{cashOnDelivery.minor}`…), as are `{sender.*}`, `{trackingNumber}` and `{externalId}`. A value that is exactly one placeholder keeps its type, and null drops the key.
- **Same guarantees as built-in carriers:** logged and scrubbed calls, 4xx answers become refusals, and the sandbox rules apply.
- **Missing operations** throw `notImplemented`.

## 💰 Rate cards

Bosta, J&T and SideUp have their own contract arithmetic. Any other carrier can use the common Egyptian contract shape:

```php
// config/couriers-eg.php → 'rate_cards'
'acme' => [
    'type' => 'zone',
    'rates' => ['1' => 60, '2' => 80],      // or per kind: ['forward' => [...], 'rto' => [...]]
    'fees' => ['free_kg' => 1, 'extra_kg_fee' => 5, 'cod_fixed' => 5, 'cod_free_up_to' => 1000,
               'cod_percent' => 1, 'insurance_percent' => 1, 'vat_percent' => 14],
    'zones' => ['cairo' => '1', 'giza' => '1', 'damietta' => '2', 'north_sinai' => ''],   // '' = not served
    'city_zones' => [['zone' => '2', 'names' => ['Obour', 'العبور']]],                   // towns priced apart
],
```

```php
use Deva7mad\LaravelCouriersEg\Data\Parcel;
use Deva7mad\LaravelCouriersEg\Enums\{Governorate, ParcelSize};

$quote = Couriers::carrier('acme')->quote(new Parcel(
    governorate: Governorate::Qalyubia,
    localities: ['مدينة العبور'],
    weightGrams: 1500, weightKnown: true,
    size: ParcelSize::Medium, sizeKnown: true,
    declaredValue: Money::of(40000),
    cashOnDelivery: Money::of(47500),
    insure: true,
))[0];

$quote->total()->format();   // "EGP 107.16"
$quote->lines;               // ['shipping' => 8000, 'weight' => 500, 'cod' => 500, 'insurance' => 400, 'vat' => 1316] (piastres)
```

A quote that can't be priced has `available === false` and a `reason`: `not_served`, `over_weight`, `no_price` or `cod_over_limit`. The full shape of the three contract cards is in [`tests/Fixtures/rate_cards.php`](tests/Fixtures/rate_cards.php) (made-up prices).

## 🧠 Status learning

Real carriers send codes nobody documented. Instead of silently showing `unknown` forever, the package:

1. **remembers each unknown code**, with how often and when it was seen and the carrier's own words;
2. **fires `UnknownStatusSeen`** the first time, so you can alert someone;
3. **suggests a mapping** from those words: "Out For Delivery", "Lost In Hub", "مرتجع", "تم التسليم"…

```console
$ php artisan couriers:statuses

+---------+-----------------+------+---------------------------+----------------------------------------------+------------+
| Carrier | Code            | Seen | Last seen                 | Carrier says                                 | Suggestion |
+---------+-----------------+------+---------------------------+----------------------------------------------+------------+
| acme    | rto_in_progress | 1    | 2026-12-07T21:50:56+00:00 | Returning to shipper after 3 failed attempts | returning  |
| acme    | lost in hub     | 1    | 2026-12-07T21:50:56+00:00 |                                              | lost       |
+---------+-----------------+------+---------------------------+----------------------------------------------+------------+

Check the suggestions, then add to config/couriers-eg.php → 'status_overrides':
    'acme' => [
        'rto_in_progress' => 'returning',
        'lost in hub' => 'lost',
    ],
```

Overrides are checked before any adapter's own table, so they can also correct a mapping. Suggestions are never applied automatically.

## 📦 Tracking and webhooks

A parcel's typical journey through `TrackingStatus`:

```mermaid
stateDiagram-v2
    direction LR
    [*] --> created
    created --> picked_up
    picked_up --> in_transit
    in_transit --> out_for_delivery
    out_for_delivery --> delivered
    out_for_delivery --> delivery_failed
    delivery_failed --> out_for_delivery
    in_transit --> on_hold
    delivery_failed --> returning
    returning --> returned
    delivered --> [*]
    returned --> [*]
```

Also `damaged`, `cancelled`, `lost` and `unknown`. Helpers: `isTerminal()`, `needsAttention()`, `rank()` (to ignore stale replays), `isShownToShopper()`, `label()`.

Turn on the webhook route and point the carrier at `https://your-app.com/webhooks/couriers/{carrier}`:

```dotenv
COURIERS_EG_WEBHOOKS=true
```

```php
use Deva7mad\LaravelCouriersEg\Events\TrackingUpdated;

Event::listen(function (TrackingUpdated $event) {
    // $event->carrier, $event->update->trackingNumber, ->status, ->occurredAt
    // carriers retry pushes: apply each $event->update->eventKey once
});
```

A push with a wrong signature or secret gets a `401` before anything is parsed. Carriers without webhooks are polled with `track()`, for example from a scheduled command.

A carrier that tells a parcel's whole route implements `TracksHistory` (Bosta and J&T): every status it went through, oldest first, with the time and the place when the carrier names one (Bosta's hub; J&T's branch province, "الجيزة", else its city or name). The last entry is where the parcel is now, so one call stands in for `track()`:

```php
use Deva7mad\LaravelCouriersEg\Contracts\TracksHistory;

$bosta = Couriers::carrier('bosta');
if ($bosta instanceof TracksHistory) {
    foreach ($bosta->history($trackingNumber, $externalId) as $step) {
        // $step->status, ->carrierStatus, ->occurredAt, ->location ("Domiatta Hub")
    }
}
```

### Destinations, collection and costs

Bosta and SideUp book only to places on their own lists. A carrier that implements `ListsAreas` returns them per governorate, so a town it does not know can be settled by a person before booking instead of being refused later. Book to the chosen place by passing its `destination`; the adapter then sends it as is and matches nothing itself. `PlaceName::match()` compares Arabic names loosely (أ/إ/آ, ة/ه, ى/ي, the article, and words such as مدينة or مركز), and two loose matches count as none.

```php
use Deva7mad\LaravelCouriersEg\Contracts\ListsAreas;
use Deva7mad\LaravelCouriersEg\Support\PlaceName;

$areas = $carrier instanceof ListsAreas ? $carrier->areas('damietta') : [];
$area = PlaceName::match($typedTown, $areas, fn ($a) => [$a->name, $a->otherName]);
$carrier->createShipment($request->with(destination: $area?->destination));
```

J&T has no address lookup, so pass its `prov`/`city`/`area` names as the `destination` when you have them. J&T also gets the collection window (`collectFrom`/`collectUntil`, both or neither), the `network` setting (your J&T branch), and the open-before-accepting instruction at the start of `remark`, because its API has no field for it. It refuses a booking before sending anything when the sender is missing its name, phone, governorate, city, area or address.

**Several pickup people or places.** The `sender` in the settings is the default. For one parcel, pass another with `sender: [...]` and the carrier's own id for the place with `pickupLocationId`:

| Carrier | The person | The place |
| --- | --- | --- |
| J&T, and the others that print a sender | `sender` (name and phone) | `sender` (governorate, city, area, address) |
| SideUp | `sender` (name and phone) | `pickupLocationId`: a SideUp area id; the street stays the account's |
| Bosta | `PickupRequest` `contactName` / `contactPhone` | `pickupLocationId`: a business location already added in Bosta; also `PickupRequest::$locationId` and `findPickup($date, $locationId)`. `ListsPickupLocations::pickupLocations()` lists them |

Costs come from the carriers that report them: `TrackingUpdate::$cost` (Bosta `shipmentFees`), `BookedShipment::$cost` (J&T `sumFreight`), and `ReportsCosts::costs()` (J&T `getWaybillInfo`). These are the carriers' own figures. They are not invoices.

## 🚚 Carriers

<table>
<thead>
<tr><th align="left">Carrier</th><th>Book</th><th>Label</th><th>Track</th><th>Cancel</th><th>Webhook</th><th>Return pickup</th><th>Quote</th></tr>
</thead>
<tbody>
<tr><td colspan="8"><b>Egypt &amp; region</b></td></tr>
<tr><td>Bosta <sup>pickups</sup></td><td align="center">✅</td><td align="center">✅</td><td align="center">✅</td><td align="center">✅</td><td align="center">✅</td><td align="center">✅</td><td align="center">contract</td></tr>
<tr><td>J&amp;T Express</td><td align="center">✅</td><td align="center">✅</td><td align="center">✅</td><td align="center">✅</td><td align="center">✅</td><td align="center">➖</td><td align="center">contract</td></tr>
<tr><td>SideUp <sup>aggregator</sup></td><td align="center">✅</td><td align="center">✅ HTML</td><td align="center">✅</td><td align="center">✅</td><td align="center">➖</td><td align="center">✅</td><td align="center">contract</td></tr>
<tr><td>Fincart <sup>aggregator</sup></td><td align="center">✅</td><td align="center">✅</td><td align="center">✅</td><td align="center">✅</td><td align="center">✅</td><td align="center">✅</td><td align="center">zone</td></tr>
<tr><td>Speedaf</td><td align="center">✅</td><td align="center">✅</td><td align="center">✅</td><td align="center">✅</td><td align="center">➖</td><td align="center">➖</td><td align="center">zone</td></tr>
<tr><td>Mylerz</td><td align="center">✅</td><td align="center">✅</td><td align="center">✅ <sup>1</sup></td><td align="center">✅</td><td align="center">➖</td><td align="center">➖</td><td align="center">zone</td></tr>
<tr><td>iMile</td><td align="center">✅</td><td align="center">✅</td><td align="center">✅ <sup>1</sup></td><td align="center">✅</td><td align="center">➖</td><td align="center">➖</td><td align="center">zone</td></tr>
<tr><td>Naqel <sup>2</sup></td><td align="center">✅</td><td align="center">✅</td><td align="center">✅ <sup>1</sup></td><td align="center">✅</td><td align="center">➖</td><td align="center">➖</td><td align="center">zone</td></tr>
<tr><td>ShipBlu</td><td align="center">✅</td><td align="center">✅</td><td align="center">✅</td><td align="center">➖</td><td align="center">➖</td><td align="center">➖</td><td align="center">zone</td></tr>
<tr><td colspan="8"><b>Global express</b></td></tr>
<tr><td>DHL Express</td><td align="center">✅</td><td align="center">✅ <sup>3</sup></td><td align="center">✅</td><td align="center">➖</td><td align="center">➖</td><td align="center">➖</td><td align="center">zone</td></tr>
<tr><td>FedEx</td><td align="center">✅</td><td align="center">at booking <sup>4</sup></td><td align="center">✅</td><td align="center">✅</td><td align="center">✅</td><td align="center">➖</td><td align="center">zone</td></tr>
<tr><td>UPS</td><td align="center">✅ <sup>5</sup></td><td align="center">✅</td><td align="center">✅</td><td align="center">✅</td><td align="center">➖</td><td align="center">➖</td><td align="center">zone</td></tr>
<tr><td>Aramex</td><td align="center">✅</td><td align="center">✅</td><td align="center">✅</td><td align="center">➖</td><td align="center">➖</td><td align="center">➖</td><td align="center">zone</td></tr>
<tr><td colspan="8"><b>Waiting for public API docs</b>: Turbo, SMSA, R2S, Egypt Post, Khazenly. Book them by hand (<code>&lt;CARRIER&gt;_BY_HAND=true</code>, still quoted from a rate card), or add them as config-only carriers once you have their docs.</td></tr>
</tbody>
</table>

<sub>
<sup>1</sup> No published status list: statuses read <code>unknown</code> until mapped, and <code>couriers:statuses</code> collects them for you.
<sup>2</sup> SOAP API with Saudi-centred docs: confirm with Naqel that your account books Egypt-to-Egypt.
<sup>3</sup> From the booking for 7 days, then DHL's waybill document.
<sup>4</sup> FedEx can't fetch a label again: keep <code>labelUrl</code> from <code>createShipment()</code> within 12 hours.
<sup>5</sup> No cash on delivery from Egypt in UPS's docs.
</sub>

> [!NOTE]
> Every adapter is built only from its carrier's official documentation. Where the docs leave something open, the adapter carries a `TODO(<carrier>)` note. Try each carrier in its sandbox before relying on it.

## 🔌 Extending

<details>
<summary><b>Keep credentials in your database</b></summary>

Bind your own `CarrierSettings`, for example one backed by an encrypted settings table edited from an admin page:

```php
use Deva7mad\LaravelCouriersEg\Contracts\CarrierSettings;

$this->app->bind(CarrierSettings::class, MyCarrierSettings::class);
```

</details>

<details>
<summary><b>Keep a call log next to your shipments</b></summary>

```php
use Deva7mad\LaravelCouriersEg\Contracts\CallLogger;
use Deva7mad\LaravelCouriersEg\Logging\CarrierCall;

$this->app->bind(CallLogger::class, fn () => new class implements CallLogger {
    public function log(CarrierCall $call): void
    {
        CarrierApiLog::create($call->toArray());   // already scrubbed of secrets and personal data
    }
});

// tie every log entry of one booking to your record
Couriers::withReference($shipment->id, fn () => Couriers::carrier('bosta')->createShipment($request));
```

Or just set `COURIERS_EG_LOG_CHANNEL=stack` to write calls to a Laravel log channel.

</details>

<details>
<summary><b>Add a carrier in PHP</b></summary>

```php
Couriers::extend('acme', fn (array $settings, CarrierHttp $http, string $name) => new AcmeProvider($settings, $http));
```

Implement `Contracts\ShippingProvider`, or extend `Carriers\CarrierProvider` to get settings, logged HTTP calls and error handling for free.

</details>

## 🌍 Translations

Carriers, statuses, sizes, governorates and errors are translated into English and Arabic under `couriers-eg::`.

```bash
php artisan vendor:publish --tag=couriers-eg-lang
```

## 🧪 Testing

```bash
composer test                  # unit tests
vendor/bin/phpstan analyse     # static analysis (level 6)
```

170 tests cover the carrier adapters against their carriers' documented payloads, the rate-card arithmetic, routing, config-only carriers, webhooks and status learning.

## 💬 Questions and ideas

Have a question, an idea, or a courier you'd like added? Start a thread in [GitHub Discussions](https://github.com/deva7mad/laravel-couriers-eg/discussions):

- [**Q&A**](https://github.com/deva7mad/laravel-couriers-eg/discussions/categories/q-a) for how-to questions
- [**Ideas**](https://github.com/deva7mad/laravel-couriers-eg/discussions/categories/ideas) for new carriers or features
- [**Show and tell**](https://github.com/deva7mad/laravel-couriers-eg/discussions/categories/show-and-tell) if you've shipped something with it

Found a bug? [Open an issue](https://github.com/deva7mad/laravel-couriers-eg/issues/new).

## 📄 License

MIT © [Ahmad Elkenany](https://github.com/deva7mad)
