<?php

/*
 * Egyptian courier integrations. Each carrier has a `sandbox` and a `production` set of keys and a
 * `mode` choosing between them. Outside APP_ENV=production the sandbox set is always used, whatever
 * the mode says (see `sandbox_outside_production`), so a developer's machine can't book a real parcel.
 *
 * Keep these somewhere else (the database, an admin page)? Bind your own
 * Deva7mad\LaravelCouriersEg\Contracts\CarrierSettings.
 *
 * A base URL left empty is one the carrier's public docs don't give (Mylerz's sandbox, Turbo
 * entirely): ask the carrier for it.
 */

$modes = fn (string $prefix, array $keys, array $defaults = []) => [
    'mode' => env("{$prefix}_MODE", 'sandbox'),
    ...collect(['sandbox', 'production'])->mapWithKeys(fn (string $mode) => [
        $mode => collect($keys)->mapWithKeys(fn (string $key) => [
            $key => env(strtoupper("{$prefix}_{$mode}_{$key}"), $defaults[$mode][$key] ?? null),
        ])->all(),
    ])->all(),
];

return [

    /** Never call a carrier's production API unless APP_ENV=production. */
    'sandbox_outside_production' => true,

    /** Seconds before a carrier call gives up (a transient CarrierException: worth retrying). */
    'timeout' => (int) env('COURIERS_EG_TIMEOUT', 20),

    /** Money::of() defaults to this currency. */
    'currency' => env('COURIERS_EG_CURRENCY', 'EGP'),

    /** How carriers' dates are read (Bosta's pickup days). */
    'timezone' => env('COURIERS_EG_TIMEZONE', 'Africa/Cairo'),

    /** A log channel to write every carrier call to (scrubbed of secrets and personal data); null logs nothing. */
    'log_channel' => env('COURIERS_EG_LOG_CHANNEL'),

    /** Where the courier collects your parcels (J&T and Aramex send it with every booking). */
    'sender' => [
        'name' => env('COURIERS_EG_SENDER_NAME'),
        'phone' => env('COURIERS_EG_SENDER_PHONE'),
        'address' => env('COURIERS_EG_SENDER_ADDRESS'),
        'area' => env('COURIERS_EG_SENDER_AREA'),
        'city' => env('COURIERS_EG_SENDER_CITY'),
        'governorate' => env('COURIERS_EG_SENDER_GOVERNORATE'),
    ],

    /**
     * POST {path}/{carrier}: carriers push tracking here and the package fires
     * Deva7mad\LaravelCouriersEg\Events\TrackingUpdated. Each carrier's signature or shared secret
     * authenticates the call. Bosta and J&T push; the others are polled with track().
     */
    'webhooks' => [
        'enabled' => (bool) env('COURIERS_EG_WEBHOOKS', false),
        'path' => env('COURIERS_EG_WEBHOOK_PATH', 'webhooks/couriers'),
        'middleware' => ['api'],
    ],

    /*
     * Couriers::router(): quote every candidate, rule out who can't take the parcel, book the best,
     * fall back to the next on failure. A carrier that was down sits out `cooldown_seconds`.
     * No carriers named: every carrier you have a rate card for.
     */
    'routing' => [
        'carriers' => array_filter(explode(',', (string) env('COURIERS_EG_ROUTING_CARRIERS', ''))),
        'strategy' => env('COURIERS_EG_ROUTING_STRATEGY', 'cheapest'),   // cheapest | priority
        'cooldown_seconds' => (int) env('COURIERS_EG_ROUTING_COOLDOWN', 300),
    ],

    /** Remember status codes no table maps (php artisan couriers:statuses lists them with suggestions). */
    'learn_statuses' => (bool) env('COURIERS_EG_LEARN_STATUSES', true),

    /**
     * Your corrections, checked before any adapter's own table: carrier => [their code => our status].
     *   'mylerz' => ['Delivered' => 'delivered', 'Out For Delivery' => 'out_for_delivery'],
     */
    'status_overrides' => [],

    'carriers' => [

        /*
         * A courier described in config alone, no PHP ('driver' => 'config'). Placeholders: the booking's
         * fields ({reference}, {receiverName}, {receiverPhone}, {addressLine}, {city}, {governorate},
         * {cashOnDelivery} in pounds, {cashOnDelivery.minor}, {weightGrams}, {description}…), {sender.*},
         * {trackingNumber} and {externalId}. Response values are dot paths into the JSON answer.
         *
         * 'acme' => [
         *     'driver' => 'config',
         *     'mode' => env('ACME_MODE', 'sandbox'),
         *     'sandbox' => ['base_url' => 'https://sandbox.acme.eg/api'],
         *     'production' => ['base_url' => 'https://api.acme.eg/api'],
         *     'auth' => ['type' => 'bearer', 'token' => env('ACME_TOKEN')],   // none | bearer | header | basic | query
         *     'endpoints' => [
         *         'create' => ['method' => 'POST', 'path' => 'orders', 'body' => [
         *             'ref' => '{reference}', 'name' => '{receiverName}', 'phone' => '{receiverPhone}',
         *             'address' => '{addressLine}, {area}, {city}', 'cod' => '{cashOnDelivery}',
         *         ], 'tracking_number' => 'data.awb', 'external_id' => 'data.id', 'label_url' => 'data.label'],
         *         'label' => ['method' => 'GET', 'path' => 'orders/{externalId}/label', 'type' => 'pdf'],  // pdf | url | base64
         *         'track' => ['method' => 'GET', 'path' => 'orders/{trackingNumber}', 'status' => 'data.status', 'occurred_at' => 'data.updated_at'],
         *         'cancel' => ['method' => 'POST', 'path' => 'orders/{externalId}/cancel'],
         *     ],
         *     'statuses' => ['NEW' => 'created', 'PICKED' => 'picked_up', 'DELIVERED' => 'delivered', 'RETURNED' => 'returned'],
         *     'webhook' => ['secret' => env('ACME_WEBHOOK_SECRET'), 'header' => 'X-Signature', 'scheme' => 'hmac_sha256',
         *                   'tracking_number' => 'awb', 'status' => 'status', 'event_id' => 'id', 'occurred_at' => 'time'],
         *     'by_hand' => false,
         * ],
         */

        // docs.bosta.co (OpenAPI spec api.yaml). Staging host from Bosta's own PHP SDK; its key comes from Bosta.
        'bosta' => [
            ...$modes('BOSTA', ['base_url', 'api_key', 'business_location_id'], [
                'sandbox' => ['base_url' => 'https://stg-app.bosta.co/api/v2'],
                'production' => ['base_url' => 'https://app.bosta.co/api/v2'],
            ]),
            // the Authorization value set in Bosta's dashboard (Settings → API Integration → webhook); Bosta sends it back on every push
            'webhook_secret' => env('BOSTA_WEBHOOK_SECRET'),
            'by_hand' => (bool) env('BOSTA_BY_HAND', false),
        ],

        // open.jtjms-eg.com (J&T Egypt open platform)
        'jnt' => [
            // uuid: the account's id on J&T's Sandbox Mgt page, added as ?uuid= so sandbox calls count toward joint debugging
            ...$modes('JNT', ['base_url', 'api_account', 'private_key', 'customer_code', 'customer_password', 'default_weight', 'uuid'], [
                'sandbox' => ['base_url' => 'https://demoopenapi.jtjms-eg.com/webopenplatformapi/api'],
                'production' => ['base_url' => 'https://openapi.jtjms-eg.com/webopenplatformapi/api'],
            ]),
            // PP_PM: freight settled monthly with J&T
            'pay_type' => env('JNT_PAY_TYPE', 'PP_PM'),
            'by_hand' => (bool) env('JNT_BY_HAND', false),
        ],

        // integration.mylerz.net/swagger/docs/v1. No sandbox host is documented; service and payment codes come from Mylerz's lookup endpoints.
        'mylerz' => [
            ...$modes('MYLERZ', ['base_url', 'username', 'password', 'service_type', 'service', 'service_category', 'payment_type_cod', 'payment_type_prepaid'], [
                'production' => ['base_url' => 'https://integration.mylerz.net'],
            ]),
            'by_hand' => (bool) env('MYLERZ_BY_HAND', false),
        ],

        // docs.shipblu.com. Staging access: email tech@shipblu.com.
        'shipblu' => [
            ...$modes('SHIPBLU', ['base_url', 'api_key', 'package_size'], [
                'sandbox' => ['base_url' => 'https://api.staging.shipblu.com/api/v1'],
                'production' => ['base_url' => 'https://api.shipblu.com/api/v1'],
            ]),
            // ShipBlu addresses by its own zone id: JSON {"<governorate>": <ShipBlu zone id>} (GET /governorates/…/zones/)
            'zones' => json_decode((string) env('SHIPBLU_ZONE_MAP', '{}'), true) ?: [],
            'by_hand' => (bool) env('SHIPBLU_BY_HAND', false),
        ],

        // Turbo Logistics: no public API manual. Every call throws CarrierException::notImplemented until one is available.
        'turbo' => [
            ...$modes('TURBO', ['base_url', 'api_key']),
            'by_hand' => (bool) env('TURBO_BY_HAND', false),
        ],

        // SideUp (eg.sideup.co/sideup-api-doc-guide): one aggregator API for PDC, J&T, FedEx, Aramex, Mylerz and SMSA.
        // No sandbox is documented for Egypt.
        'sideup' => [
            // the Merchant API token generated on the SideUp portal, sent as a bearer token
            ...$modes('SIDEUP', ['base_url', 'api_token'], [
                'production' => ['base_url' => 'https://portal.eg.sideup.co/api/merchants'],
            ]),
            // the courier when the request names none (pdc, jnt, fedex, aramex, mylerz, smsa); empty lets SideUp assign one
            'default_courier' => env('SIDEUP_DEFAULT_COURIER'),
            'by_hand' => (bool) env('SIDEUP_BY_HAND', false),
        ],

        // Aramex Shipping Services API v2. Product, payment and service codes come from your Aramex account manager.
        'aramex' => [
            ...$modes('ARAMEX', [
                'base_url', 'username', 'password', 'version', 'account_number', 'account_pin', 'account_entity', 'account_country_code',
                'product_group', 'product_type', 'payment_type', 'services_cod', 'default_weight', 'label_report_id',
            ], [
                // test: the Shipping Services API manual, Appendix G "Testing URLs"
                'sandbox' => ['base_url' => 'https://ws.dev.aramex.net/ShippingAPI.V2'],
                'production' => ['base_url' => 'https://ws.aramex.net/ShippingAPI.V2'],
            ]),
            'by_hand' => (bool) env('ARAMEX_BY_HAND', false),
        ],

        // UPS REST APIs (OpenAPI specs: github.com/UPS-API/api-documentation). OAuth client credentials; service code per your UPS contract.
        // No COD from Egypt in the spec (refused before sending); webhooks need a token endpoint you host, so tracking is polled.
        'ups' => [
            ...$modes('UPS', ['base_url', 'client_id', 'client_secret', 'account_number', 'service_code', 'packaging_code', 'default_weight'], [
                'sandbox' => ['base_url' => 'https://wwwcie.ups.com'],
                'production' => ['base_url' => 'https://onlinetools.ups.com'],
            ]),
            'by_hand' => (bool) env('UPS_BY_HAND', false),
        ],

        // DHL Express MyDHL API (developer.dhl.com/api-reference/dhl-express-mydhl-api, spec 3.4.1): Basic auth + shipper account.
        // product_code defaults to N (EXPRESS DOMESTIC); the sender needs name and phone. No shipment cancel in the API.
        'dhl' => [
            ...$modes('DHL', ['base_url', 'username', 'password', 'account_number', 'product_code', 'default_weight'], [
                'sandbox' => ['base_url' => 'https://express.api.dhl.com/mydhlapi/test'],
                'production' => ['base_url' => 'https://express.api.dhl.com/mydhlapi'],
            ]),
            'by_hand' => (bool) env('DHL_BY_HAND', false),
        ],

        // Naqel SOAP API (naqelexpress.com/en/sa/pdfs/naqel-api-documentation + XMLShippingService.asmx samples). base_url is
        // the .asmx address itself. No test host documented; load type and city codes come from Naqel. Egypt-domestic: confirm with Naqel.
        'naqel' => [
            ...$modes('NAQEL', ['base_url', 'client_id', 'password', 'api_version', 'load_type_id', 'sender_country_code', 'sender_city_code', 'default_weight'], [
                'sandbox' => ['api_version' => '9.0'],
                'production' => ['base_url' => 'https://infotrack.naqelexpress.com/NaqelAPIServices/NaqelAPI/9.0/XMLShippingService.asmx', 'api_version' => '9.0'],
            ]),
            // StickerSize for GetWaybillSticker: FourMSixthInches (4x6"), FourMFourInches, A4, …
            'sticker_size' => env('NAQEL_STICKER_SIZE', 'FourMSixthInches'),
            'by_hand' => (bool) env('NAQEL_BY_HAND', false),
        ],

        // Speedaf open API (apis.speedaf.com/doc/en): DES-encrypted, md5-signed. The server's IP must be on Speedaf's whitelist.
        'speedaf' => [
            ...$modes('SPEEDAF', ['base_url', 'app_code', 'secret_key', 'customer_code', 'platform_source', 'pay_method', 'label_type', 'default_weight'], [
                'sandbox' => ['base_url' => 'https://uat-api.speedaf.com'],
                'production' => ['base_url' => 'https://apis.speedaf.com'],
            ]),
            'by_hand' => (bool) env('SPEEDAF_BY_HAND', false),
        ],

        // FedEx REST APIs (developer.fedex.com: API Authorization, Ship, Track, Advanced Integrated Visibility webhook).
        // service_type is agreed with FedEx (no Egypt default in the docs). Labels: keep labelUrl, it expires after 12 hours.
        'fedex' => [
            ...$modes('FEDEX', ['base_url', 'client_id', 'client_secret', 'account_number', 'service_type', 'pickup_type', 'label_stock_type', 'default_weight', 'webhook_secret'], [
                'sandbox' => ['base_url' => 'https://apis-sandbox.fedex.com'],
                'production' => ['base_url' => 'https://apis.fedex.com'],
            ]),
            'by_hand' => (bool) env('FEDEX_BY_HAND', false),
        ],

        // Fincart (fincart.gitbook.io/fincart-api): one Egyptian aggregator API booking 25+ couriers; Fincart picks the courier.
        'fincart' => [
            // the merchant portal's Access Token, sent as the bare Authorization header; pickup_location_id empty = the default location
            ...$modes('FINCART', ['base_url', 'api_token', 'pickup_location_id'], [
                'sandbox' => ['base_url' => 'https://api.dev.fincart.io'],
                'production' => ['base_url' => 'https://api.fincart.io'],
            ]),
            // the Secret Token set on the portal's Webhook Details (sent back as Authorization); choose POST there
            'webhook_secret' => env('FINCART_WEBHOOK_SECRET'),
            'service_type' => env('FINCART_SERVICE_TYPE', 'standard'),   // standard | same-day
            'label_type' => env('FINCART_LABEL_TYPE'),                    // paper (A5) | a6 | thermal
            'by_hand' => (bool) env('FINCART_BY_HAND', false),
        ],

        // iMile open platform (developer.imile.com → APIs): signed JSON envelope, 2-hour token. Its track-status list isn't
        // published, so most statuses read "unknown" until you map them (couriers:statuses). default_volume in cm³ (required by iMile).
        'imile' => [
            ...$modes('IMILE', ['base_url', 'customer_id', 'secret_key', 'logistics_product_code', 'default_weight', 'default_volume', 'pickup_service'], [
                'sandbox' => ['base_url' => 'https://uat-openapi.52imile.cn'],
                'production' => ['base_url' => 'https://openapi.imile.com'],
            ]),
            'by_hand' => (bool) env('IMILE_BY_HAND', false),
        ],

        // No public API docs yet: placeholders (every call throws notImplemented). Set by_hand to book them by hand and still quote from a rate card.
        'smsa' => ['by_hand' => (bool) env('SMSA_BY_HAND', false)],          // REST docs only inside SMSA's merchant portal
        'r2s' => ['by_hand' => (bool) env('R2S_BY_HAND', false)],
        'egypt_post' => ['by_hand' => (bool) env('EGYPT_POST_BY_HAND', false)],
        'khazenly' => ['by_hand' => (bool) env('KHAZENLY_BY_HAND', false)],
    ],

    /*
     * Your contracts' prices, for quote(). Bosta, J&T and SideUp have their own RateCard; ANY carrier
     * (config-only ones too) can use the common shape with 'type' => 'zone' (Pricing\ZoneRateCard:
     * price per zone, extra kg, COD, insurance, VAT). EGP and percent, as the contracts state them.
     * Leave a carrier out and its quote() throws CarrierException::notImplemented.
     * Bosta's shape (see the README for the others):
     *
     *   'bosta' => [
     *       'rates' => ['forward' => ['1' => 85, '2' => 92, …], 'rto' => […], 'exchange' => […], 'return_pickup' => […]],
     *       'fees' => ['size_large' => 5, 'cod_free_up_to' => 2000, 'cod_percent' => 1, 'insurance_percent' => 0.5, 'vat_percent' => 14, …],
     *       'zones' => ['cairo' => '1', 'giza' => '1', 'alexandria' => '2', …, 'north_sinai' => ''],   // '' = not served
     *       'city_zones' => [['zone' => '2', 'names' => ['Obour', 'العبور']]],                       // towns priced apart
     *   ],
     */
    'rate_cards' => [],
];
