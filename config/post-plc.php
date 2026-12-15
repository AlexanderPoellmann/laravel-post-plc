<?php

declare(strict_types=1);

return [
    /*
     * A blank value, empty after trimming (such as PLC_TIMEOUT= in .env),
     * counts as unset for every setting, as null does: the fallback or default
     * applies.
     */

    /*
     * The profile that container-resolved services use. When it is unset,
     * they use the top-level account below.
     */
    'default_profile' => env('PLC_PROFILE'),

    /*
     * The default account. client_id and org_unit_id are whole numbers from 1
     * to 2147483647, written with digits only; org_unit_guid is a GUID. A value
     * with another format throws InvalidPlcConfiguration. Unset values fall
     * back to the legacy services.post-plc keys. With empty credentials,
     * isConfigured() is false and every call throws, except under
     * LaravelPostPlc::fake().
     */
    'client_id' => env('PLC_CLIENT_ID'),
    'org_unit_id' => env('PLC_ORG_UNIT_ID'),
    'org_unit_guid' => env('PLC_ORG_UNIT_GUID'),

    /*
     * Optional. Sent as CustomerProduct ("Kunden System Information"), at most
     * 15 characters, such as 'Shop AT'. When unset, CustomerProduct is not
     * sent.
     */
    'identifier' => env('PLC_IDENTIFIER'),
    'sandbox' => env('PLC_SANDBOX'),

    /*
     * PLC expects dates in Austrian local time without an offset. Dates are
     * converted to this time zone, Europe/Vienna when unset, before they are
     * sent.
     */
    'timezone' => env('PLC_TIMEZONE', 'Europe/Vienna'),

    /*
     * The PLC service addresses, sent as SoapClient's location. A WSDL address
     * (ending in ?wsdl) is rejected. They must use https; plain http is
     * accepted only for localhost, 127.0.0.1 and [::1]. When unset, the default
     * addresses apply.
     */
    'endpoints' => [
        'production' => env('PLC_ENDPOINT', 'https://plc.post.at/Post.Webservice/ShippingService.svc/secure'),
        'sandbox' => env('PLC_SANDBOX_ENDPOINT', 'https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc/secure'),
    ],

    /*
     * SOAP client settings, shared by all profiles. Timeouts are whole seconds,
     * at least 1, and trace is true or false. Another value throws
     * InvalidPlcConfiguration; unset uses the default.
     *
     * With trace enabled, PlcResponse and PlcRequestException carry the raw
     * request and response XML, which contains credentials and label data.
     * Independent of trace, SoapClient keeps the last request and response in
     * memory until the next call.
     */
    'soap' => [
        // Unset: the WSDL bundled with the package. Otherwise a local path or an https URL.
        'wsdl' => env('PLC_WSDL'),
        // The longest wait for the connection to PLC.
        'connect_timeout' => env('PLC_CONNECT_TIMEOUT', 10),
        // The longest wait for each read of the response, not for the whole call.
        // Also applies to loading a remote WSDL.
        'timeout' => env('PLC_TIMEOUT', 60),
        'trace' => env('PLC_TRACE', false),
    ],

    /*
     * Named profiles for applications with several stores, tenants or
     * contracts. Each profile must set client_id, org_unit_id and
     * org_unit_guid; they are never taken from the top-level settings, so a
     * blank one is missing.
     * identifier, sandbox and endpoints fall back to the top-level settings
     * when a profile leaves them unset.
     */
    'profiles' => [
        // 'store-b' => [
        //     'client_id' => env('PLC_STORE_B_CLIENT_ID'),
        //     'org_unit_id' => env('PLC_STORE_B_ORG_UNIT_ID'),
        //     'org_unit_guid' => env('PLC_STORE_B_ORG_UNIT_GUID'),
        //     // Optional, at most 15 characters.
        //     'identifier' => env('PLC_STORE_B_IDENTIFIER', 'Store B'),
        //     'sandbox' => env('PLC_STORE_B_SANDBOX', false),
        //     // Optional: service addresses for this profile only.
        //     'endpoints' => [
        //         'production' => 'https://plc.post.at/Post.Webservice/ShippingService.svc/secure',
        //         'sandbox' => 'https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc/secure',
        //     ],
        // ],
    ],

    'capabilities' => [
        /*
         * The result of GetAllowedServicesForCountry is cached for ttl seconds.
         * A ttl of 0 or less switches caching off, even when enabled is true.
         */
        'cache' => [
            'enabled' => env('PLC_CAPABILITIES_CACHE', true),
            'ttl' => env('PLC_CAPABILITIES_CACHE_TTL', 21600),
        ],

        /*
         * Which of the products and services that GetAllowedServicesForCountry
         * returns your application offers. An empty enabled_products enables
         * every product. The policy is advisory: neither the validator nor the
         * shipping adapter applies it. Call ServicePolicy from your application.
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
     * Austrian Post's tracking web service, separate from PLC and with its own
     * credentials. Without a username or password, tracking is not configured:
     * ParcelTracker::isConfigured() is false and find() throws
     * InvalidPlcConfiguration. Profiles do not apply to tracking.
     */
    'tracking' => [
        'username' => env('PLC_TRACKING_USERNAME'),
        'password' => env('PLC_TRACKING_PASSWORD'),
        // Must use https; plain http is accepted only for localhost, 127.0.0.1 and [::1].
        'endpoint' => env('PLC_TRACKING_ENDPOINT', 'https://customerservices.post.at/api/v1/GetParcelDetail?format=json'),
        // Optional. Sent as DebitorNumber; when unset, DebitorNumber is not sent.
        'debitor_number' => env('PLC_TRACKING_DEBITOR_NUMBER'),
        // Whole seconds, at least 1: the longest wait for the whole request, and for the connection.
        'timeout' => env('PLC_TRACKING_TIMEOUT', 10),
        'connect_timeout' => env('PLC_TRACKING_CONNECT_TIMEOUT', 5),
        // Austrian Post allows at most 50 requests per hour. A whole number of at least 1.
        'max_requests_per_hour' => env('PLC_TRACKING_MAX_REQUESTS_PER_HOUR', 50),
        // How long a result is cached, in seconds. 0 switches caching off.
        'cache_ttl' => env('PLC_TRACKING_CACHE_TTL', 600),
    ],

    /*
     * Austrian Post's tracking feed ("Trackingdaten an Kunden"): hourly XML
     * files on Austrian Post's SFTP server, read with TrackingFeedFetcher.
     * Needs phpseclib/phpseclib ^3. Without a username, private key or host
     * key fingerprint, the feed is not configured and run() throws
     * TrackingFeedNotConfigured. Authentication is by key only.
     */
    'tracking_feed' => [
        // A host name: Austrian Post requires the DNS name, so an IP address is rejected.
        'host' => env('PLC_TRACKING_FEED_HOST', 'mft.post.at'),
        'port' => env('PLC_TRACKING_FEED_PORT', 22),
        'username' => env('PLC_TRACKING_FEED_USERNAME'),
        // The path of the private key file, and its passphrase, if it has one.
        'private_key' => env('PLC_TRACKING_FEED_PRIVATE_KEY'),
        'private_key_passphrase' => env('PLC_TRACKING_FEED_PRIVATE_KEY_PASSPHRASE'),
        // The SHA256 fingerprint of the server's host key, as ssh-keygen -lf prints it.
        'host_key_fingerprint' => env('PLC_TRACKING_FEED_HOST_KEY_FINGERPRINT'),
        // Optional. The date the key expires at Austrian Post, as Y-m-d; see keyExpiresInDays().
        'key_expires_at' => env('PLC_TRACKING_FEED_KEY_EXPIRES_AT'),
        'directory' => env('PLC_TRACKING_FEED_DIRECTORY', '.'),
        // Whole seconds, at least 1: for the connection, and for each SFTP request.
        'timeout' => env('PLC_TRACKING_FEED_TIMEOUT', 30),
        // Austrian Post allows one connection attempt per minute: whole seconds, at least 60.
        'connection_interval' => env('PLC_TRACKING_FEED_CONNECTION_INTERVAL', 60),
        // The cache store of the last attempt, the blocked state and the lock; unset for the default store.
        // A cache flush clears the blocked state: prefer a store that php artisan cache:clear does not flush.
        'cache_store' => env('PLC_TRACKING_FEED_CACHE_STORE'),
        // Austrian Post's maintenance window, in Vienna time. Unset: Sunday 15:00 to 17:00. [] has none.
        'maintenance_windows' => [
            ['day' => 'sunday', 'from' => '15:00', 'until' => '17:00'],
        ],
    ],

    /*
     * The EU countries, for the customs checks of ShipmentValidator. Special
     * customs territories can differ from their ISO country: bind your own
     * CustomsRequirementResolver when you need postcode-level precision.
     */
    'customs' => [
        'eu_country_codes' => [
            'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR',
            'GR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO',
            'SE', 'SI', 'SK',
        ],
    ],
];
