<?php

declare(strict_types=1);

return [
    'default_profile' => env('PLC_PROFILE'),

    /*
     * The default account. client_id and org_unit_id are whole numbers (digits
     * only, 1 to 2147483647), org_unit_guid is a GUID. A value with another
     * format throws InvalidPlcConfiguration. Unset values fall back to the
     * legacy services.post-plc keys; empty credentials leave the package
     * unconfigured (isConfigured() is false).
     */
    'client_id' => env('PLC_CLIENT_ID'),
    'org_unit_id' => env('PLC_ORG_UNIT_ID'),
    'org_unit_guid' => env('PLC_ORG_UNIT_GUID'),

    /*
     * Optional. Sent as CustomerProduct, which Post calls "Kunden System
     * Information": at most 15 characters, such as 'Shop AT'. When unset,
     * CustomerProduct is not sent.
     */
    'identifier' => env('PLC_IDENTIFIER'),
    'sandbox' => env('PLC_SANDBOX'),

    /*
     * PLC expects dates in Austrian local time without an offset. Dates are
     * converted to this time zone before they are sent.
     */
    'timezone' => env('PLC_TIMEZONE', 'Europe/Vienna'),

    /*
     * PLC service addresses, sent as SoapClient's location. These are not WSDL
     * addresses: a value ending in ?wsdl is rejected.
     */
    'endpoints' => [
        'production' => env('PLC_ENDPOINT', 'https://plc.post.at/Post.Webservice/ShippingService.svc/secure'),
        'sandbox' => env('PLC_SANDBOX_ENDPOINT', 'https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc/secure'),
    ],

    /*
     * SOAP client settings, shared by all profiles. Timeouts are in seconds.
     * With trace enabled, PlcResponse and PlcRequestException carry the raw
     * request and response XML, which contains credentials and label data.
     */
    'soap' => [
        // null: the WSDL bundled with the package. Otherwise a local path or URL.
        'wsdl' => env('PLC_WSDL'),
        'connect_timeout' => (int) env('PLC_CONNECT_TIMEOUT', 10),
        'timeout' => (int) env('PLC_TIMEOUT', 60),
        'trace' => (bool) env('PLC_TRACE', false),
    ],

    /*
     * Optional named profiles for multi-store, multi-tenant or multi-contract
     * applications. A profile must define client_id, org_unit_id and
     * org_unit_guid itself, all three: credentials are never taken from the
     * top-level settings, and a missing one throws InvalidPlcConfiguration.
     * identifier, sandbox and endpoints fall back to the top-level settings.
     */
    'profiles' => [
        // 'warehouse-at' => [
        //     'client_id' => env('PLC_WAREHOUSE_AT_CLIENT_ID'),
        //     'org_unit_id' => env('PLC_WAREHOUSE_AT_ORG_UNIT_ID'),
        //     'org_unit_guid' => env('PLC_WAREHOUSE_AT_ORG_UNIT_GUID'),
        //     // Optional, at most 15 characters.
        //     'identifier' => env('PLC_WAREHOUSE_AT_IDENTIFIER', 'Shop AT'),
        //     'sandbox' => env('PLC_WAREHOUSE_AT_SANDBOX', false),
        //     // Optional: service addresses for this profile only.
        //     'endpoints' => [
        //         'production' => 'https://plc.post.at/Post.Webservice/ShippingService.svc/secure',
        //         'sandbox' => 'https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc/secure',
        //     ],
        // ],
    ],

    'capabilities' => [
        'cache' => [
            'enabled' => env('PLC_CAPABILITIES_CACHE', true),
            'ttl' => (int) env('PLC_CAPABILITIES_CACHE_TTL', 21600),
        ],

        /*
         * Merchant policy layered on top of GetAllowedServicesForCountry.
         * Empty enabled_products means: use every product returned by PLC.
         */
        'policy' => [
            'enabled_products' => [],
            'disabled_products' => [],
            'disabled_features' => [
                // '*' => ['006'],
                // '45' => ['054'],
            ],
            'preferred_products' => [
                // 'AT' => '10',
                // 'DE' => '45',
                // '*' => '70',
            ],
            'fallback_product' => null,
        ],
    ],

    /*
     * Country-level customs preflight. Special customs territories can differ from
     * their ISO country, so applications may replace the CustomsRequirementResolver
     * binding when postcode/territory-level precision is required.
     */
    'customs' => [
        'eu_country_codes' => [
            'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR',
            'GR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO',
            'SE', 'SI', 'SK',
        ],
    ],
];
