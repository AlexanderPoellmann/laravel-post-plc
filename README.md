# Laravel Post PLC

A Laravel integration for Austrian Post's Post Label Center (PLC), built on Spatie's Laravel package conventions.

[![Latest Version on Packagist](https://img.shields.io/packagist/v/alexanderpoellmann/laravel-post-plc.svg?style=flat-square)](https://packagist.org/packages/alexanderpoellmann/laravel-post-plc)
[![GitHub Tests Action Status](https://img.shields.io/github/actions/workflow/status/alexanderpoellmann/laravel-post-plc/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/alexanderpoellmann/laravel-post-plc/actions?query=workflow%3Arun-tests+branch%3Amain)
[![GitHub Code Style Action Status](https://img.shields.io/github/actions/workflow/status/alexanderpoellmann/laravel-post-plc/fix-php-code-style-issues.yml?branch=main&label=code%20style&style=flat-square)](https://github.com/alexanderpoellmann/laravel-post-plc/actions?query=workflow%3A"Fix+PHP+code+style+issues"+branch%3Amain)
[![Total Downloads](https://img.shields.io/packagist/dt/alexanderpoellmann/laravel-post-plc.svg?style=flat-square)](https://packagist.org/packages/alexanderpoellmann/laravel-post-plc)

## PLC documentation

Austrian Post publishes the API description and example requests, responses and labels on its [Post Label Center documentation page](https://www.post.at/g/c/post-labelcenter-dokumente).

The package models PLC API v2.0 (2025-02-26) with all 14 operations. Its enums follow the PLC mapping file (`PLCMapping.xlsx`, published 2026-11 and still labeled 2.0):

- 21 products, plus Paket Kompakt (`17`), which PLC offers but the file does not list yet;
- 53 of the 54 additional services. The missing one, `047` Vertragssendung persönlich, is discontinued.

Legacy product codes from earlier PLC documentation stay available for existing contracts.

## Installation

The package requires PHP 8.4 or later with the `soap` extension, and Laravel 12 or 13.

```bash
composer require alexanderpoellmann/laravel-post-plc
```

Publish the configuration when you want to customize endpoints, capability caching, product policy or customs-country handling:

```bash
php artisan vendor:publish --tag="laravel-post-plc-config"
```

Configure the default PLC account in `.env`:

```dotenv
PLC_CLIENT_ID=
PLC_ORG_UNIT_ID=
PLC_ORG_UNIT_GUID=
PLC_IDENTIFIER="Shop AT"
PLC_SANDBOX=true
```

`PLC_CLIENT_ID` and `PLC_ORG_UNIT_ID` are whole numbers and `PLC_ORG_UNIT_GUID` is a GUID, as the PLC schema declares them. A value with another format throws `InvalidPlcConfiguration` when the configuration loads (see [Multiple PLC accounts / profiles](#multiple-plc-accounts--profiles)). `PLC_IDENTIFIER` is optional.

Every call checks the credentials first. `request()` and `call()` throw `InvalidPlcConfiguration` before anything is sent when `client_id`, `org_unit_id` or `org_unit_guid` is empty. The check is skipped under `LaravelPostPlc::fake()`, which sends nothing to PLC, so your application's tests need no credentials. A transport you bind or pass yourself is checked like the real one.

The legacy `services.post-plc` configuration remains supported as a fallback.

### Environment variables

| Variable | Configuration key | Default |
|---|---|---|
| `PLC_CLIENT_ID`, `PLC_ORG_UNIT_ID`, `PLC_ORG_UNIT_GUID` | `client_id`, `org_unit_id`, `org_unit_guid` | `services.post-plc.*`, otherwise empty |
| `PLC_IDENTIFIER` | `identifier` | `services.post-plc.identifier`, otherwise none |
| `PLC_SANDBOX` | `sandbox` | `services.post-plc.sandbox`, otherwise `false` |
| `PLC_PROFILE` | `default_profile` | none: the top-level account |
| `PLC_TIMEZONE` | `timezone` | `Europe/Vienna` |
| `PLC_ENDPOINT`, `PLC_SANDBOX_ENDPOINT` | `endpoints.production`, `endpoints.sandbox` | the PLC service addresses |
| `PLC_WSDL` | `soap.wsdl` | the bundled WSDL |
| `PLC_CONNECT_TIMEOUT`, `PLC_TIMEOUT` | `soap.connect_timeout`, `soap.timeout` | `10`, `60` seconds |
| `PLC_TRACE` | `soap.trace` | `false` |
| `PLC_CAPABILITIES_CACHE` | `capabilities.cache.enabled` | `true` |
| `PLC_CAPABILITIES_CACHE_TTL` | `capabilities.cache.ttl` | `21600` seconds |
| `PLC_TRACKING_*` | `tracking.*` | see [Tracking setup](#tracking-setup) |
| `PLC_TRACKING_FEED_*` | `tracking_feed.*` | see [Tracking feed setup](#tracking-feed-setup) |

All keys are under `post-plc`. A blank value, such as `PLC_TIMEOUT=` in `.env`, counts as unset for every setting, as `null` does: the default in the table applies. Profile credentials are never inherited, so a blank one is missing (see [Multiple PLC accounts / profiles](#multiple-plc-accounts--profiles)).

### Endpoints, WSDL and timeouts

```php
// config/post-plc.php
'endpoints' => [
    'production' => env('PLC_ENDPOINT', 'https://plc.post.at/Post.Webservice/ShippingService.svc/secure'),
    'sandbox' => env('PLC_SANDBOX_ENDPOINT', 'https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc/secure'),
],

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
```

The endpoints are the PLC service addresses, sent as `SoapClient`'s `location`. `PLC_SANDBOX` selects one, and a profile can override them with its own `endpoints`. A value that is not a URL with a host, or that is a WSDL or XSD address (`?wsdl`, `?singleWsdl`, `?wsdl=…`, `?xsd=…`), throws `InvalidPlcConfiguration` when the configuration loads.

Every endpoint, top level and profile, must use `https`, because every request carries your credentials and the recipient's data. Plain `http` is accepted only for `localhost`, `127.0.0.1` and `[::1]`, such as a local proxy or test server. The same rule applies to a `PLC_WSDL` that is a URL; a local path is not affected.

The package ships the PLC WSDL and XSDs in `resources/wsdl/` and loads them locally, so no schema is downloaded at runtime. Set `PLC_WSDL` to a path or an `https` URL to use another copy, for example `https://plc.post.at/Post.Webservice/ShippingService.svc?wsdl`. A relative path is resolved against the application's base path.

Timeouts are whole seconds, at least 1. `connect_timeout` limits the wait for the connection. `timeout` limits each read of the response, so a response that keeps arriving slowly can take longer in total. Creating a shipment can take several seconds: a timeout after PLC received the request leaves a shipment you do not know about (outcome `Unknown`, see [Errors and recovery](#errors-and-recovery)).

With `PLC_TRACE=true`, `PlcResponse` and `PlcRequestException` carry the raw request and response XML. The XML contains your credentials and the label data, so enable it only for debugging and do not log it unfiltered. Independent of this setting, `SoapClient` keeps the last request and response in memory until the next call, because the package reads the HTTP status of a failed call from it. In a queue or Octane worker, that is until the worker's next PLC call.

`sandbox`, `trace` and `capabilities.cache.enabled` must be true or false: `true`, `false`, `1`, `0`, or one of the strings `"true"`, `"false"`, `"on"`, `"off"`, `"yes"`, `"no"`, `"1"`, `"0"`. `timeout`, `connect_timeout` and `capabilities.cache.ttl` must be whole numbers, such as `60` or `"60"` (not `"60.0"` or `"060"`). Any other value throws `InvalidPlcConfiguration`, which names the key and the expected kind but not the value. `"0"` and `"false"` are not blank. These rules matter most for profiles loaded from a database or JSON, which do not go through `env()`.

`soap.*` applies to all profiles. The `SoapClient` comes from the `SoapClientFactory` contract. The default, `DefaultSoapClientFactory`, builds the package's `PlcSoapClient` with `SOAP_SINGLE_ELEMENT_ARRAYS` and keep-alive. It caches the bundled WSDL in memory only, and a configured `PLC_WSDL` in memory and on disk. Bind your own factory to change the client options, and return a `PlcSoapClient` or a subclass from it: with a plain `SoapClient`, every fault has the outcome `Unknown`.

## Shared shipping contracts

`PostPlcShippingAdapter` implements `Carrier` and `CreatesShipments` from `alexanderpoellmann/shipping-contracts`. Its carrier identifier is `post-plc`. Select the Austrian Post product on the adapter; the shared shipment contains only addresses, parcels, a reference and an optional shipping date. The adapter requires the reference.

```php
use AlexanderPoellmann\LaravelPostPlc\Enums\PostProductCodes;
use AlexanderPoellmann\LaravelPostPlc\Shipping\PostPlcShippingAdapter;
use AlexanderPoellmann\Shipping\Data\Address;
use AlexanderPoellmann\Shipping\Data\Parcel;
use AlexanderPoellmann\Shipping\Data\Shipment;

$adapter = app(PostPlcShippingAdapter::class)
    ->forProduct(PostProductCodes::PaketOesterreich);

$result = $adapter->createShipment(new Shipment(
    sender: new Address('Sender GmbH', 'Rochusmarkt', '1030', 'Wien', 'AT', houseNumber: '5'),
    recipient: new Address('Recipient GmbH', 'Hauptplatz', '4020', 'Linz', 'AT', houseNumber: '1'),
    parcels: [new Parcel(weightInGrams: 1200, lengthInMillimeters: 300, widthInMillimeters: 200, heightInMillimeters: 100)],
    reference: 'ORDER-42',
));

foreach ($result->trackingNumbers as $trackingNumber) {
    $trackingNumber->value;   // The parcel number, with leading zeros.
    $trackingNumber->aliases; // The parcel's other tracking codes, such as a partner carrier's code.
}

foreach ($result->labels as $label) {
    $label->contents; // Decoded PDF bytes or raw ZPL text.
    $label->mimeType;
    $label->trackingNumber; // Null for a document covering multiple parcels.
}
```

`forProduct()` also accepts a `ProductCode` or a string. `forProduct()` and `withPrinter()` return new adapters, so a configured instance can be reused without changing the container's adapter. Printer settings stay PLC-specific:

```php
use AlexanderPoellmann\LaravelPostPlc\Enums\LabelSizes;
use AlexanderPoellmann\LaravelPostPlc\Enums\PaperLayouts;
use AlexanderPoellmann\LaravelPostPlc\Enums\PrinterLanguages;

$thermal = $adapter->withPrinter(
    language: PrinterLanguages::ZPL2,
    labelSize: LabelSizes::SHORT,
    paperLayout: PaperLayouts::SHORT,
);
```

The adapter supports PDF, ZPL2 and None through `ImportShipment`. JPEG, GIF and PNG need the `ImportShipmentReturnImage` operation and are rejected by the adapter. PDF is decoded from the base64 response; ZPL stays raw text. A response with both PDF and ZPL data returns both documents.

### Tracking codes and tracking numbers

A tracking code is any `Code` in a parcel's `ColloCodeList`. A parcel can have several, such as Austrian Post's parcel number and a partner carrier's code. The adapter returns one tracking number per parcel that has at least one tracking code:

- `value` is the parcel number: the code with `NumberTypeID` `213`, the barcode on Austrian Post's domestic labels. A parcel without a `213` code gets its first non-empty code as the value.
- `aliases` holds the parcel's other non-empty codes, in response order. For product 45 to Germany, PLC lists the partner's code (`NumberTypeID` `122201`, the main barcode of the partner network) before the `213` code; the partner's code becomes an alias.

Parcels without a tracking code get no tracking number. A document is linked to a tracking number only when the response contains exactly one parcel and one tracking number.

### Weights, dimensions and the shipping date

Weights are converted from grams to kilograms. Dimensions are rounded up from millimeters to whole centimeters. The shipping date maps to `ShippingDateTimeFrom` in Austrian local time without an offset: `2026-09-25 10:30:00 UTC` is sent as `2026-09-25T12:30:00` (see [Dates and time zone](#dates-and-time-zone)).

### The reference

The adapter requires `Shipment::$reference` and sends it as both `Number` and `OUShipperReference1`. The `ImportShipment` response carries no shipment number, and `CancelShipments` needs the `Number`, so the reference is the only handle for canceling the shipment or looking it up in PLC. Before anything is sent, `ShipmentValidationException` is thrown with the code `shipment.reference_required` for a missing or blank reference, and `shipment.reference_length` for one longer than 50 characters (the limit of `Number`). `ShipmentValidator::validateReference()` runs the same check. PLC does not enforce unique numbers, so use a reference that is unique in your application, such as an order ID.

### Errors

The adapter runs `ShipmentValidator` before sending and throws `ShipmentValidationException` for invalid input. A missing product throws `LogicException`; an invalid product or printer setting throws `InvalidArgumentException`. PLC errors and failed calls throw `PlcRequestException` or `PlcResponseException` (see [Errors and recovery](#errors-and-recovery)). The adapter never retries. Use the native shipment API below for customs articles, additional services, return settings and other PLC fields that the shared shipment cannot express.

### Discovery

Laravel registers the adapter as a scoped service under the shared `shipping.adapters` tag. It does not bind `Carrier` or a capability interface globally, so an application can discover the Austrian Post and DPD adapters and select the one it needs:

```php
foreach (app()->tagged('shipping.adapters') as $carrier) {
    $carrier->carrier();
}
```

The tagged adapter still needs `forProduct()` before use. For a named PLC account, use `app(PostPlcShippingAdapter::class)->forProfile('store-b')` (see [Multiple PLC accounts / profiles](#multiple-plc-accounts--profiles)).

The adapter does not implement `DownloadsLabels`, because it returns label contents directly, or `CancelsShipments`, because canceling in PLC needs the shipment's `Number` and possibly all its tracking codes. Tracking, standalone label creation and pickup scheduling are outside the shared capability API.

## Build and import a shipment

```php
use AlexanderPoellmann\LaravelPostPlc\Classes\Address;
use AlexanderPoellmann\LaravelPostPlc\Classes\Collo;
use AlexanderPoellmann\LaravelPostPlc\Classes\Shipment;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\FeatureRow;
use AlexanderPoellmann\LaravelPostPlc\Enums\PostProductCodes;
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Facades\LaravelPostPlc;

$from = (new Address)
    ->name('Absender GmbH')
    ->street('Rochusmarkt 5')
    ->postCode('1030')
    ->city('Wien')
    ->countryCode('AT')
    ->phone('+431234567')
    ->email('shipping@example.com')
    ->get();

$to = (new Address)
    ->name('Musterfirma GmbH', 'c/o Maria Muster')
    ->street('Landesgerichtsstraße 1')
    ->postCode('1010')
    ->city('Wien')
    ->countryCode('AT')
    ->email('recipient@example.com')
    ->get();

$shipment = (new Shipment)
    ->withPrinter()
    ->withNumber('ORDER-12345')
    ->using(PostProductCodes::PaketPremiumOesterreichB2B)
    ->from($from)
    ->to($to)
    ->withFeatures([
        FeatureRow::cashOnDelivery(
            amount: 199.99,
            currency: 'EUR',
            iban: 'AT000000000000000000',
            bic: 'BICCODE',
            accountHolder: 'Muster GmbH',
            paymentReference: 'ORDER-12345',
        ),
    ])
    ->parcels([
        (new Collo)->weight(0.4)->get(),
    ])
    ->get();

LaravelPostPlc::request(ServiceMethods::ImportShipment, $shipment, asRow: true);

$result = LaravelPostPlc::toObject();
```

`withPrinter()` uses the PLC defaults (label size `100x200`, paper layout `2xA5inA4`, PDF, UTF-8) unless overridden.

`FeatureRow::cashOnDelivery()`, `cashOnDeliveryInternational()`, `valueShipment()` and `additionalInsurance()` send a float amount rounded to cents, with two fraction digits and a dot: `199.99` as `"199.99"`, `10.0` as `"10.00"`. `NAN` and `INF` throw `InvalidArgumentException`. An int or a decimal string is sent as written, so pass a string such as `"199.99"` to control the format yourself. `FeatureRow::make()` does not format amounts.

Return settings say what Austrian Post does with a shipment it cannot deliver. `returnMode(ReturnOptions $option, ?int $days = null)` sets the return option (Rücksendeoption), sent as `ReturnOptionID`: `Instant`, `AfterDays` (with the days, sent as `ReturnDays`) or `Obsolete`. `returnPath(ReturnPaths $path)` sets the return route (Rücksendeweg), sent as `ReturnModeID`: `LandSea` or `Air`.

```php
$shipment->returnMode(ReturnOptions::AfterDays, 5)->returnPath(ReturnPaths::Air);
```

### Dates and time zone

PLC expects dates as `xs:dateTime` in Austrian local time without an offset, for example `2025-01-31T13:00:00`. The package sends every date in this form: `ShippingDateTimeFrom` and `ShippingDateTimeTo` (`shippingWindow()`), `ShipmentDocumentEntry` `DocumentDate` and the pickup `PickupDateTimeWindow` `Date`.

- `DateTimeInterface` values are converted to the configured time zone.
- Strings are accepted as `Y-m-d` (midnight), `Y-m-d H:i`, `Y-m-d H:i:s`, `Y-m-d\TH:i` or `Y-m-d\TH:i:s`. Without an offset, they are local time and are not converted. Fractional seconds are dropped. A trailing `Z` or `±HH:MM` converts the value to the configured time zone.
- Any other value, such as `tomorrow`, `31.01.2025` or `2025-02-30`, is sent unchanged and reported by the validators: `shipment.datetime_format`, or `10089` for the pickup `Date`. `ShipmentValidator` also reports `shipment.shipping_window` when `ShippingDateTimeTo` is earlier than `ShippingDateTimeFrom`.

The time zone is `Europe/Vienna` unless you set `PLC_TIMEZONE` (`post-plc.timezone`). It applies to all profiles. An unknown identifier throws `InvalidPlcConfiguration` when the first date is formatted. `PlcDateTime::format()` formats your own values:

```php
use AlexanderPoellmann\LaravelPostPlc\Support\PlcDateTime;

PlcDateTime::format(new DateTimeImmutable('2025-01-31 12:00:00', new DateTimeZone('UTC'))); // 2025-01-31T13:00:00
PlcDateTime::format('2025-01-31 13:00');                                                    // 2025-01-31T13:00:00
```

`DocumentDate` and the pickup `Date` accept `DateTimeInterface` when the DTO is created with `from()`, for example `PickupDateTimeWindowRow::from(['Date' => $date, ...])`. The constructor accepts strings only and does not normalize them.

## Validate before sending

`ShipmentValidator` checks a shipment locally and returns every problem it finds at once:

```php
use AlexanderPoellmann\LaravelPostPlc\Validation\ShipmentValidator;

$validation = app(ShipmentValidator::class)->validate($shipment);
$validation->throwIfInvalid();
```

It covers address lengths, the route scope of known products, contact requirements, incompatible delivery services, weights, return settings, cash-on-delivery and insurance data, German branch delivery, and customs articles.

Each `ValidationError` has a `code`, a `path` and a `message`. Where the PLC mapping file (sheet "Fehlercodes") has a code for a rule, `code` is that code without the `SN#` prefix: `10038` for `SN#10038`, which `$result->has('10038')` checks. Other rules use the package's own codes. `ShipmentValidator` and `PickupOrderValidator` report these PLC codes:

| Code | Rule | "Fehlercodes" row |
|---|---|---|
| `10008` | A `ColloCodeRow` in a request's `ColloCodeList` needs a `Code` | 10 |
| `10030` | Wunsch-Postfiliale (`052`) needs the recipient's phone or email | 32 |
| `10032` | Wunsch-Abholstation (`053`) needs the recipient's phone or email | 34 |
| `10037` | Cash on delivery: `Value3` must be IBAN, BIC and holder, separated by pipes | 39 |
| `10038` | Cash on delivery (`006`, `022`): a positive amount, at most EUR 25,000.00 | 40 |
| `10039` | Value shipment (`011`): at most EUR 10,000.00 | 41 |
| `10044` | Sender or recipient must be in Austria | 46 |
| `10048` | Wunsch-Zeitfenster (`118`) needs Wunsch-Tag (`143`) | 50 |
| `10051` | Persönlich (`045`) and Wunsch-Abholstation (`053`) cannot be combined | 53 |
| `10052` | Cash on delivery and Wunsch-Abholstation (`053`) cannot be combined | 54 |
| `10056` | The product is not usable for the destination (route scope, or not returned by `GetAllowedServicesForCountry`) | 58 |
| `10070` | Next Day (`65`) needs the recipient's phone and email | 72 |
| `10071` | Same Day (`64`) with Fresh (`116`) needs the recipient's phone and email | 73 |
| `10074` | Customs: the sender's phone or email | 76 |
| `10075` | Customs: the recipient's phone or email | 77 |
| `10076` | Customs: every parcel needs an article, and goods need their mandatory fields | 78 |
| `10077` | Customs: all articles in one currency | 79 |
| `10079` | Customs: HS tariff number of 6 to 10 digits | 81 |
| `10081` | The service is not offered for the product (`GetAllowedServicesForCountry`) | 83 |
| `10089` | Pickup: `PickupDateTimeWindow` needs `Date` in the PLC date format, `TimeFrom` and `TimeTo`; each field is reported on its own path | 91 |
| `10090` | Pickup: `NumberOfPackages` a positive whole number, no empty entry in `ShipmentNumberList` | 92 |
| `10093` | Pickup: `SecurePickupLocationTypeID` set for `Secure` only | 95 |
| `10094` | Pickup: `OtherSecurePickupLocation` for location type 6 ("Other") | 96 |
| `10096` | Pickup: terms and conditions accepted | 98 |
| `10097` | Customs: article value greater than 0 | 99 |
| `10098` | Wertpaket Premium (`97`): at most one parcel | 100 |
| `10099` | Wertpaket Premium (`97`): the recipient's email | 101 |

The EUR limits of `10038` and `10039` apply when the currency (`Value2`) is `EUR`. Phone numbers and email addresses are checked for presence only. `SN#10100` (the delivery time windows of Wertpaket Premium and Zeitfensterzustellung) is not checked, because the mapping file does not say which field carries the time window or in what format.

The package's own codes for service values are `feature.amount_required`, `feature.currency_required`, `feature.value_required`, `feature.date_format` (PostPay's order date, `Y-m-d`), `feature.value_too_long` and `feature.amount_precision`. `feature.amount_precision` is an amount in EUR with more than two fraction digits, for cash on delivery (`006`, `022`) and value shipments (`011`). The package accepts an amount as a plain decimal: an optional sign, digits and an optional fraction after a dot, without an exponent or spaces.

`ReturnLabelService` also reports `shipment.credentials_mismatch` when the row's `ClientID`, `OrgUnitID` or `OrgUnitGuid` differs from the profile the service sends with. The message names the field, not the value.

PLC remains the authority for rules that depend on your customer setup, the postcode, Austrian Post's current configuration or contract-specific logic.

## Customer-specific products and features

`GetAllowedServicesForCountry` returns the products and services your account can use:

```php
use AlexanderPoellmann\LaravelPostPlc\Resolvers\AllowedServicesResolver;

$capabilities = app(AllowedServicesResolver::class)->forCountries('DE');

foreach ($capabilities->products() as $product) {
    $product->code->value;
    $product->name;
    $product->contractProduct; // PLC's "Vertragsprodukt Ja/Nein" flag
    $product->order;
    $product->featureCodes();
}

$capabilities->allowsProduct('45');
$capabilities->allowsFeature('45', '054');
```

The result is cached per PLC account, endpoint and countries. `capabilities.cache.enabled` (`PLC_CAPABILITIES_CACHE`) switches the cache on or off, and `capabilities.cache.ttl` (`PLC_CAPABILITIES_CACHE_TTL`) sets its lifetime in seconds. A `ttl` of `0` or less switches caching off, even when `enabled` is `true`. Refresh a result with `forCountries('DE', fresh: true)`, or remove a country with `forget('DE')`. A PLC error throws `PlcRequestException` and is never cached as an empty catalog.

`contractProduct` is PLC metadata. The package does not read it as proof that the customer has a contract for the product.

### Merchant product policy

To hide products or services that PLC offers, configure a policy, for example:

```php
// config/post-plc.php
'capabilities' => [
    'policy' => [
        'enabled_products' => ['10', '45'],
        'disabled_products' => [],
        'disabled_features' => [
            '*' => ['006'],      // hide cash on delivery for every product
            '45' => ['054'],     // hide sender info on this product
        ],
        'preferred_products' => [
            'AT' => '10',
            'DE' => '45',
            '*' => '70',
        ],
        'fallback_product' => null,
    ],
],
```

```php
use AlexanderPoellmann\LaravelPostPlc\Policies\ServicePolicy;

$policy = app(ServicePolicy::class);

$policy->allowsProduct($capabilities, '45');
$policy->allowsFeature($capabilities, '45', '054');
$preferred = $policy->preferredProduct($capabilities, 'DE');
```

`preferredProduct()` tries the destination country, then `*`, then `fallback_product`, and skips products that PLC does not offer or the policy disables. An empty `enabled_products` enables every product PLC returns.

The policy is advisory. Neither `ShipmentValidator` nor the shipping adapter applies it: a shipment with a disabled product or service is validated and sent like any other. Call `ServicePolicy` from your application, for example to build the list of products you offer.

## Product and service codes outside the enums

Enums cover every product and additional service in the PLC mapping file except the discontinued `047`. To send a code that is not in the enums yet, use `ProductCode`, `FeatureCode` or a raw string:

```php
use AlexanderPoellmann\LaravelPostPlc\ValueObjects\ProductCode;

$shipment = (new Shipment)
    ->using(ProductCode::from('NEW-PRODUCT'))
    ->to($to)
    ->get();

FeatureRow::make('999', 'value');
```

Known codes are available through `PostProductCodes` and `Features`. `PostProductCodes::apiValue()` keeps leading zeros, as in `01` and `04`.

## Return labels

`ReturnShipmentFactory` builds return shipments, and `ReturnLabelService` sends them and returns the label.

### Domestic printable return

```php
use AlexanderPoellmann\LaravelPostPlc\Returns\ReturnLabelService;
use AlexanderPoellmann\LaravelPostPlc\Returns\ReturnShipmentFactory;

$returnShipment = app(ReturnShipmentFactory::class)->fromAddresses(
    sender: $customerAddress,
    recipient: $warehouseAddress,
);

$result = app(ReturnLabelService::class)->createLabel($returnShipment);

$pdf = $result->pdfData;
```

For an Austrian sender and an Austrian return recipient, the factory uses `Retourpaket` (`28`) and a PDF printer. The service validates the shipment before sending it. Failures throw `PlcRequestException` or `PlcResponseException`, as for the shipping adapter (see [Errors and recovery](#errors-and-recovery)).

### QR / paperless domestic return

```php
$result = app(ReturnLabelService::class)->createQr($returnShipment);

$qrPngBase64 = $result->qrCode;
$code128Base64 = $result->code128;
```

`createQr()` uses `ImportShipmentAndGenerateBarcode`. The PLC mapping file lists QR codes for Retourpaket (`28`) and for shipments with Business Paketmarke (`179`, `FeatureRow::businessParcelStamp()`). For another known product, `createQr()` throws `InvalidArgumentException`.

### Create a return from an outbound shipment

```php
$returnShipment = app(ReturnShipmentFactory::class)->fromOutbound(
    outbound: $originalShipment,
    returnRecipient: $warehouseAddress,
);
```

The original recipient becomes the return sender. An international return needs an explicit product: PLC has two international return products (`04`, `63`), and the right one depends on your contract.

```php
use AlexanderPoellmann\LaravelPostPlc\Enums\PostProductCodes;

$returnShipment = app(ReturnShipmentFactory::class)->fromOutbound(
    $originalShipment,
    $warehouseAddress,
    PostProductCodes::RetourpaketInternational,
    parcels: [(new \AlexanderPoellmann\LaravelPostPlc\Classes\Collo)->weight(1.2)->get()],
);
```

Pass the return parcels explicitly; outbound tracking codes and contents are not copied. A return across a customs border also needs article data and the sender's and recipient's contacts.

## Multiple PLC accounts / profiles

The top-level configuration is the default account. Applications with several stores, tenants or contracts can define named profiles:

```php
// config/post-plc.php
'profiles' => [
    'store-b' => [
        'client_id' => env('PLC_STORE_B_CLIENT_ID'),
        'org_unit_id' => env('PLC_STORE_B_ORG_UNIT_ID'),
        'org_unit_guid' => env('PLC_STORE_B_ORG_UNIT_GUID'),
        // Optional, at most 15 characters.
        'identifier' => env('PLC_STORE_B_IDENTIFIER', 'Store B'),
        'sandbox' => env('PLC_STORE_B_SANDBOX', false),
        // Optional: service addresses for this profile only.
        'endpoints' => [
            'production' => 'https://plc.post.at/Post.Webservice/ShippingService.svc/secure',
            'sandbox' => 'https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc/secure',
        ],
    ],
],
```

Each profile must set all three credentials: `client_id`, `org_unit_id` and `org_unit_guid`. They are never taken from the top-level settings or from `services.post-plc`, because PLC rejects a client ID with another account's GUID (`SN#10005`). A profile that lacks one throws `InvalidPlcConfiguration` when it is loaded, naming the profile and the missing keys:

```text
PLC profile [store-b] does not define org_unit_guid.
```

`identifier`, `sandbox` and `endpoints` may be left out of a profile or left blank; they then come from the top-level settings:

| Key | Profile | Top level | Legacy | Otherwise |
|---|---|---|---|---|
| `client_id`, `org_unit_id`, `org_unit_guid` | required | – | – | `InvalidPlcConfiguration` |
| `identifier` | `identifier` | `post-plc.identifier` | `services.post-plc.identifier` | `null` |
| `sandbox` | `sandbox` | `post-plc.sandbox` | `services.post-plc.sandbox` | `false` |
| `endpoints.production`, `endpoints.sandbox` | `endpoints.*` | `post-plc.endpoints.*` | – | the PLC service addresses |

The top-level configuration reads `client_id`, `org_unit_id` and `org_unit_guid` from `post-plc.*`, falling back to `services.post-plc.client-id`, `org-unit-id` and `org-unit-guid`. Empty top-level credentials are allowed: `isConfigured()` is then `false`, and `assertConfigured()` throws.

`default_profile` (`PLC_PROFILE`) names the profile that container-resolved services use. When it is unset, they use the top-level account.

### Formats

Every configuration, top level or profile, is checked when it is built:

| Key | Format (PLC schema) |
|---|---|
| `client_id`, `org_unit_id` | `xs:int`, positive: digits only, 1 to 2147483647 |
| `org_unit_guid` | `ser:guid`: hexadecimal digits in groups of 8-4-4-4-12, either case |
| `identifier` | at most 15 characters |

A malformed non-empty value throws `InvalidPlcConfiguration`, naming the key and the profile but not the value.

An array or object where the package expects a string, number or boolean throws `InvalidPlcConfiguration` with the full key, such as `post-plc.profiles.store-b.client_id`, and the type it found. This covers the credentials, `identifier`, `sandbox`, the endpoints, `soap.*`, `capabilities.cache.*`, and the codes in `capabilities.policy` and `customs.eu_country_codes`. A profile's `endpoints` must be an array.

A profile name cannot contain a dot, because `config()` reads a dot as a nested key: `fromConfig('store.b')` and `forProfile('store.b')` throw `InvalidPlcConfiguration`. Use a name such as `store-b`.

`identifier` is optional. It is sent as `CustomerProduct`, which the PLC documentation calls "Kunden System Information" (for example `ERP SYS XXX V3.35`), at most 15 characters. Without an identifier, `CustomerProduct` is not sent and `getIdentifier()` returns `null`. The application name is not used as a default.

### Services for a profile

The client and every service have `forProfile(string|PlcConfiguration $profile)`. It returns a new instance that sends with the profile's credentials to the profile's endpoint, and leaves the instance it is called on unchanged:

```php
use AlexanderPoellmann\LaravelPostPlc\LaravelPostPlc;
use AlexanderPoellmann\LaravelPostPlc\Resolvers\AllowedServicesResolver;
use AlexanderPoellmann\LaravelPostPlc\Returns\ReturnLabelService;
use AlexanderPoellmann\LaravelPostPlc\Returns\ReturnShipmentFactory;
use AlexanderPoellmann\LaravelPostPlc\Shipping\PostPlcShippingAdapter;

$client = app(LaravelPostPlc::class)->forProfile('store-b');
$adapter = app(PostPlcShippingAdapter::class)->forProfile('store-b')->forProduct('10');
$capabilities = app(AllowedServicesResolver::class)->forProfile('store-b');
$factory = app(ReturnShipmentFactory::class)->forProfile('store-b');
$returns = app(ReturnLabelService::class)->forProfile('store-b');

$returns->createLabel($returns->factory()->fromAddresses($customer, $warehouse));
```

- The returned client has its own credentials and response state and reuses the configured transport.
- The adapter keeps its product and printer settings.
- `AllowedServicesResolver` caches each profile's services separately, by endpoint and credentials.
- `ReturnLabelService::factory()` switches with the service, so a row built with it carries the credentials of the profile it is sent to.

Container-resolved services use the default account. Build and send a row with the same profile: a `store-b` row sent through `app(ReturnLabelService::class)` goes to the default account, which rejects it.

## PLC API v2.0 operations

`ServiceMethods` contains every operation of PLC API v2.0:

- `ImportShipment`
- `ImportShipmentAndGenerateBarcode`
- `ImportShipmentReturnImage`
- `ImportShipmentForce`
- `ImportAddress`
- `PerformEndOfDay` (PLC responds with `SN#10120` when no shipment has all its labels printed.)
- `PerformEndOfDaySelect`
- `CancelShipments`
- `GetAllowedServicesForCountry`
- `GetAvailableTimeWindowsForPickupOrder`
- `ImportPickupOrderBusiness`
- `CancelPickupOrder`
- `BuildGroupageShipment`
- `CompleteGroupageShipment`

Typed DTOs cover the groupage rows and requests and the pickup orders (`ImportPickupOrderBusiness`).

`toObject()` hydrates the response of every operation into a DTO named after the XSD response, in `AlexanderPoellmann\LaravelPostPlc\DataTransferObjects`:

| Operation | `toObject()` returns | Its properties |
|---|---|---|
| `ImportShipment` | `ImportShipmentResult` | `ImportShipmentResult` (list of `ColloRow`), `zplLabelData`, `pdfData`, `shipmentDocuments`, `errorCode`, `errorMessage` |
| `ImportShipmentAndGenerateBarcode` | `ImportShipmentAndGenerateBarcodeResult` | as above, plus `qrCode`, `code128` |
| `ImportShipmentReturnImage` | `ImportShipmentReturnImageResult` | `ImportShipmentReturnImageResult` (list of `ColloRow`), `imageData` (list of strings), `shipmentDocuments`, `errorCode`, `errorMessage` |
| `ImportShipmentForce` | `ImportShipmentForceResult` | as `ImportShipmentResult` |
| `ImportAddress` | `ImportAddressResult` | `errorCode`, `errorMessage` |
| `PerformEndOfDay` | `PerformEndOfDayResult` | `PerformEndOfDayResult`, `errorCode`, `errorMessage` |
| `PerformEndOfDaySelect` | `PerformEndOfDaySelectResult` | `PerformEndOfDaySelectResult`, `errorList` (list of `ErrorRow`) |
| `CancelShipments` | `CancelShipmentsResult` | `CancelShipmentsResult` (list of `CancelShipmentResult`) |
| `GetAllowedServicesForCountry` | `GetAllowedServicesForCountryResult` | `GetAllowedServicesForCountryResult` (list of `CarrierServiceRow`), `errorCode`, `errorMessage` |
| `GetAvailableTimeWindowsForPickupOrder` | `GetAvailableTimeWindowsForPickupOrderResult` | `GetAvailableTimeWindowsForPickupOrderResult` (list of `PickupDateTimeWindowRow`), `errorCode`, `errorMessage` |
| `ImportPickupOrderBusiness` | `ImportPickupOrderBusinessResult` | `ImportPickupOrderBusinessResult`, `errorCode`, `errorMessage` |
| `CancelPickupOrder` | `CancelPickupOrderResult` | `errorCode`, `errorMessage` |
| `BuildGroupageShipment` | `BuildGroupageShipmentResult` | `errorCode`, `errorMessage` |
| `CompleteGroupageShipment` | `CompleteGroupageShipmentResult` | `CompleteGroupageShipmentResult` (one `ColloRow`), `labelData`, `errorCode`, `errorMessage` |

Response DTOs accept SOAP collections with one or several parcels, tracking codes and images. Their properties are nullable wherever the schema allows nil; `ColloCodeRow::$OUCarrierThirdPartyID`, for example, is `null` in real responses. `xs:decimal` values (`Weight`, `Quantity`, `ValueOfGoodsPerUnit`, `ConsumerUnitNetWeight`), which `SoapClient` returns as strings such as `"1.2000"`, are read as numbers; a value that is not a decimal fails hydration. `toArray()` keeps the raw response structure. Printer languages are `PDF`, `ZPL2`, `JPEG`, `GIF`, `PNG` and `None`.

### `toObject()` and `errorCode`

`toObject()` and `toData()` hydrate the response and do not throw on `errorCode`. The shipping adapter and `ReturnLabelService` check `errorCode` for you. When you call `ImportShipmentReturnImage`, `ImportShipmentForce` or `CompleteGroupageShipment` yourself, check `errorCode` before you use the labels or codes. `PlcRequestException::fromErrorResponse()` builds the exception the adapter would throw (see [Errors and recovery](#errors-and-recovery)):

```php
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcRequestException;

$response = $client->request(ServiceMethods::ImportShipmentForce, $row, asRow: true);
$result = $client->toObject();

if (filled($result->errorCode)) {
    throw PlcRequestException::fromErrorResponse($response);
}
```

For shipment-creating operations, `toObject()`, `toData()`, `toArray()` and `toCollection()` throw `PlcResponseException` when the response cannot be read. `toArray()` and `toCollection()` do not hydrate: if you hydrate the result yourself, keep `getResponse()` until you are done.

## Customs and importer data

The API v2.0 importer and customs address fields are supported, including `OUImporterAddress`, authorized exporter identification, customs duty and tax account numbers, and province codes:

```php
$importer = (new Address)
    ->name('Importer GmbH')
    ->street('Importweg 1')
    ->postCode('1010')
    ->city('Wien')
    ->countryCode('AT')
    ->customsDutyAccountNumber('...')
    ->customsTaxAccountNumber('...')
    ->provinceCode('AT-9')
    ->get();

$shipment = (new Shipment)
    // ...
    ->importer($importer)
    ->referenceBarcodeType('C')
    ->get();
```

Use `ColloArticleRow::documents()` and `ColloArticleRow::goods()` for customs contents.

## Errors and recovery

A failed call throws `PlcRequestException` or `PlcResponseException`. `PlcRequestException::$outcome` (`Enums\PlcCallOutcome`) says what happened to the request:

| Outcome | What happened | What to do |
|---|---|---|
| `NotSent` | PLC never received a complete request: the WSDL could not be loaded, `SoapClient` refused the request, or no connection could be made. | Resend it. |
| `Rejected` | PLC responded and did not carry out the request: an `errorCode` without tracking codes or shipment documents, an HTTP status that refuses the request (such as 401 or 404), a fault raised before the operation ran, or a SOAP `Client` fault to a read-only operation. | Fix the cause (`errorCode`, `errorMessage`), then resend. |
| `Unknown` | PLC may have carried out the request: a timeout or broken connection after sending, another HTTP error (such as 500 or 429), any other SOAP fault, an empty or undecodable response, or an `errorCode` next to tracking codes or shipment documents. | Look it up in PLC before resending: the shipment, the pickup order, the end-of-day closing. A read-only operation can be resent. |
| `PlcResponseException` | PLC responded to a shipment-creating operation, but the response could not be decoded, was empty, had no tracking code, or could not be turned into DTOs or labels. | If the message says the shipment exists, do not resend. Otherwise look it up in PLC first. |

Read-only operations are `GetAllowedServicesForCountry` and `GetAvailableTimeWindowsForPickupOrder` (`ServiceMethods::isReadOnly()`). Shipment-creating operations are `ImportShipment`, `ImportShipmentAndGenerateBarcode`, `ImportShipmentReturnImage`, `ImportShipmentForce` and `CompleteGroupageShipment` (`ServiceMethods::createsShipment()`). For every other operation, an empty response throws `PlcRequestException` with the `errorCode` `PlcRequestException::EMPTY_RESPONSE`. The exact fault codes and HTTP statuses are documented on `PlcCallOutcome` and `SoapPlcTransport`.

What to do:

- Branch on the helpers rather than the outcome. `isSafeToResend()`: resend the same request. `mayHaveChangedState()`: look the request up in PLC first. `mayHaveCreatedShipment()`: the same, for a shipment-creating operation. After `Rejected`, all three are `false`: correct the request first.
- On `PlcResponseException`, store `$exception->trackingCodes` and the response before anything else. `$exception->response->result` is the decoded response, including `pdfData` or `zplLabelData`. When it is `null`, `$exception->response->responseXml` holds the raw response, also without `PLC_TRACE`.
- Log the message of either exception: it names the tracking codes and never contains label data.

```php
try {
    $result = $adapter->createShipment($shipment);
} catch (PlcResponseException $exception) {
    $order->update([
        'tracking_codes' => $exception->trackingCodes,
        'plc_response' => $exception->response->result === null
            ? $exception->response->responseXml
            : $exception->response->toArray(),
    ]);
    report($exception);
} catch (PlcRequestException $exception) {
    $order->update(['plc_state' => match (true) {
        $exception->mayHaveChangedState() => 'check_in_plc',
        $exception->isSafeToResend() => 'retry',
        default => 'needs_correction',
    }]);
}
```

`PlcRequestException` also carries `$method`, `$errorCode` and `$errorMessage`: the PLC `errorCode` and `errorMessage`, or the fault code and fault string, with the `SoapFault` as `getPrevious()`. `$response` is set when PLC responded with an `errorCode` or an empty body. With `PLC_TRACE=true`, `$requestXml` and `$responseXml` hold the XML of the failed call.

### Error responses and error records

- An error response can carry an error label. PLC responds to a rejected import (for example `SN#10035`) with HTTP 200, the parcels without codes, and a PDF in `pdfData` that reads "Fehler". Never print `pdfData` without checking `errorCode`.
- Every rejected import leaves an error record in PLC under the `Number` that was sent: a shipment without tracking codes. `CancelShipments` cannot find it (`SN#10020`); clean it up in the PLC web interface. Resending under the same number creates a second record next to it.
- PLC does not enforce unique shipment numbers. A lookup by number can list several records, such as an error record and a valid shipment. Only a record with a tracking code is a shipment; cancel it by `Number` together with its tracking codes.

## Tracking parcels

Austrian Post runs a tracking web service (`GetParcelDetail`) next to PLC. It has its own credentials, which you get from Austrian Post. `ParcelTracker` looks up a parcel there and returns every event of it, and of every other parcel in the same shipment:

```php
use AlexanderPoellmann\LaravelPostPlc\Tracking\ParcelTracker;

$tracking = app(ParcelTracker::class)->find('1012345500000000000016');

if ($tracking === null) {
    // Austrian Post knows no such parcel for your account.
}

$parcel = $tracking->parcel('1012345500000000000016');

$parcel->latestEvent()?->EventTimestamp;               // CarbonImmutable
$parcel->latestEvent()?->ParcelEventReasonDescription; // "Sendung in Verteilung"
$parcel->reachedStep()?->IconCode;                     // "IV"
```

The parcel number is the tracking number the shipping adapter returns (see [Tracking codes and tracking numbers](#tracking-codes-and-tracking-numbers)). A blank one throws `InvalidArgumentException`.

`find()` has two optional arguments. `since:` returns only the events from that moment on. `fresh: true` skips the cache.

### Tracking setup

```dotenv
PLC_TRACKING_USERNAME=
PLC_TRACKING_PASSWORD=
```

| Variable | Key under `post-plc.tracking` | Default |
|---|---|---|
| `PLC_TRACKING_USERNAME`, `PLC_TRACKING_PASSWORD` | `username`, `password` | none: tracking is not configured |
| `PLC_TRACKING_ENDPOINT` | `endpoint` | `https://customerservices.post.at/api/v1/GetParcelDetail?format=json` |
| `PLC_TRACKING_DEBITOR_NUMBER` | `debitor_number` | none: `DebitorNumber` is not sent |
| `PLC_TRACKING_TIMEOUT`, `PLC_TRACKING_CONNECT_TIMEOUT` | `timeout`, `connect_timeout` | `10`, `5` seconds |
| `PLC_TRACKING_MAX_REQUESTS_PER_HOUR` | `max_requests_per_hour` | `50` |
| `PLC_TRACKING_CACHE_TTL` | `cache_ttl` | `600` seconds |

Tracking is optional. Without a username or password, `isConfigured()` is `false`, and `find()` throws `InvalidPlcConfiguration` with the missing keys. Set the debitor number only when Austrian Post has not linked one to your user.

The values follow the same rules as the PLC settings: a blank value counts as unset, the endpoint must use `https` except on a loopback host, and the numbers must be whole numbers. `cache_ttl` must be at least 0, the other numbers at least 1. Profiles do not apply to tracking.

### On demand, at most 50 requests per hour

Austrian Post allows this service for on-demand requests only, for example when a customer asks about a parcel. Do not poll it, do not look parcels up in a scheduled job, and do not look a parcel up on every view of a page. The limit is 50 requests per hour.

The package enforces the limit with Laravel's `RateLimiter`, per endpoint and username:

- The hour starts with the first request. When the limit is reached, `find()` throws `TrackingRateLimitExceeded` and sends nothing; `$retryAfter` holds the seconds until the next request is possible.
- Every request counts, also one that fails or finds no parcel. Cached results do not count.
- The counter is in the cache. With several servers, use a cache store that they share.

A result is cached in the default cache store for `cache_ttl` seconds; `0` switches caching off. Unknown parcels and failures are not cached. Each `since:` moment has its own cache entry, so pass a fixed moment rather than one relative to `now()`. A cached result can contain personal data, such as the recipient's name.

### What the response contains

`ShipmentTracking` has the shipment fields and its `Parcels`. Each `TrackedParcel` has its `ParcelEvents`, sorted by `EventTimestamp` with the oldest first, and its progress steps in `IconDescriptionList`. The properties have the names Austrian Post uses. An empty value is `null`, or `[]` for a list.

| `ShipmentTracking` | Meaning |
|---|---|
| `CustomerIdentCode` | Austrian Post's customer ID the shipment was booked under, such as the five-digit ID of a PLC account (not `post-plc.identifier`) |
| `CustomerShipmentNr` | The shipment number; for a PLC shipment, the `Number` sent to PLC |
| `ShpRefNr`, `CostCenterRefNr`, `AlternativeRefNr` | The shipment reference, the cost center and the alternative reference |
| `DeliveryDay` | The expected delivery day |
| `DeliveryTimeFrameFrom`, `DeliveryTimeFrameTo` | The expected delivery window, as strings such as `09:00:00` |
| `ProductName` | The name of the product |
| `SapOrderNr`, `SapInvoiceNr` | Lists of Austrian Post's SAP order and invoice numbers, when they exist already |
| `Parcels` | The parcels; `parcel($identCode)` returns one by its `IdentCode`, or `null` |

| `TrackedParcel` | Meaning |
|---|---|
| `IdentCode`, `ReferenceIdentCode` | The current and the original parcel number |
| `ReferencedParcelIdentCode` | The number of the referenced parcel: the `IdentCode` of the return parcel |
| `ColliRefNr` | The parcel reference |
| `Weight` | The weight; the documentation names no unit |
| `IconDescriptionList` | The steps as received. `steps()` sorts them by `IconOrder`, and `reachedStep()` returns the last one whose `IconStatus` is `true`. |
| `ParcelEvents` | The events; `latestEvent()` returns the last one |

| `ParcelEvent` | Meaning |
|---|---|
| `EventTimestamp` | When the event happened |
| `EventCountry`, `EventPostalCode`, `EventLocation` | Where it happened: the two-letter country code, the postcode and the place |
| `ParcelEventReasonCode`, `ParcelEventTypeCode` | The event's reason code and type code |
| `ParcelEventReasonDescription`, `ParcelEventReasonDescriptionEn` | The description in German and in English |
| `TrackingState` | A state code. The documentation says that it is the code of a step, but it is not always one: do not match events to steps by it. |
| `ConsigneeName` | The recipient's name, when it was recorded on delivery |
| `Remark` | A remark, when one was recorded |
| `BranchKey` | Identifies the Austrian Post location, for some events only |
| `Depository`, `EndOfStorageDate`, `PickupCode` | The postcode of the place that holds the parcel, the end of the storage period and the pickup code |
| `Amount` | The cash-on-delivery amount |
| `PickupLink` | The URL of the notification page |

The documentation adds two limits. `BranchKey` is currently filled only for `BEI`-`EAW`, `HIA`-`HO` and `CLA`-`CAF` events. For an address clarification, `Depository`, `EndOfStorageDate`, `PickupCode`, `Amount` and `PickupLink` are filled only for the `CLA`-`CAF` event.

Dates are `CarbonImmutable`. Austrian Post sends them in Austrian local time without an offset, so they are read in `post-plc.timezone`. A date with an offset keeps it.

The codes are strings, because Austrian Post's code lists are not part of the package. The steps seen so far are `AN`, `IV`, `IZ` and `ZU`, in this order.

### Tracking errors

| What happened | Result |
|---|---|
| Austrian Post knows no such parcel for your account (404) | `null` |
| Austrian Post refused the credentials (401) | `InvalidPlcConfiguration` |
| The limit is reached | `TrackingRateLimitExceeded`, a `PostTrackingException` |
| Austrian Post rejected the request (400) or failed (5xx) | `PostTrackingException` |
| A timeout, or no connection | `PostTrackingException` without a `$status` |
| The response could not be read | `PostTrackingException` |

`PostTrackingException` has the `$status`, and Austrian Post's `$description` and `$exceptionList` when the response contains them. It never contains your credentials or the tracking data. The package does not retry.

A lookup only reads from Austrian Post, so every failed lookup can be repeated later. Fix the configuration first after `InvalidPlcConfiguration`, and wait for `$retryAfter` after `TrackingRateLimitExceeded`:

```php
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PostTrackingException;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\TrackingRateLimitExceeded;

try {
    $tracking = $tracker->find($order->parcel_number);
} catch (TrackingRateLimitExceeded $exception) {
    return back()->with('status', "Tracking is available again in {$exception->retryAfter} seconds.");
} catch (PostTrackingException $exception) {
    report($exception);
}
```

### Faking the tracker

`ParcelTracker::fake()` replaces the tracker in the container. Your tests need no credentials and no `Http::fake()`:

```php
$tracker = ParcelTracker::fake([
    'Parcels' => [[
        'IdentCode' => '1012345500000000000016',
        'ParcelEvents' => [
            ['EventTimestamp' => '2026-12-11T19:56:04', 'ParcelEventReasonDescription' => 'Sendung in Verteilung'],
        ],
    ]],
]);

// ... run the code that looks up the parcel ...

$tracker->assertLookedUp('1012345500000000000016');
```

The response is an array in the shape of the JSON response, a `ShipmentTracking`, or `null` for an unknown parcel, which is the default. A callable receives the parcel number, `$since` and `$fresh`, and returns one of these or throws, for example a `PostTrackingException`.

`assertLookedUp()` without an argument accepts any parcel, and `assertNothingLookedUp()` expects no lookup. `$tracker->lookups` holds every lookup with `parcelNumber`, `since` and `fresh`. `isConfigured()` is `true` on the fake. Call `fake()` before the code under test resolves the tracker: a `ParcelTracker` that was injected earlier is not replaced.

## Tracking feed over SFTP

Austrian Post can also send the tracking events of your parcels as files: the "Trackingdaten an Kunden" service puts an XML file on its SFTP server, `mft.post.at`, every hour. `TrackingFeedFetcher` downloads these files, and `TrackingFeedParser` reads them. Unlike `ParcelTracker`, this service is meant for scheduled jobs.

The fetcher needs `phpseclib/phpseclib` ^3, which the package only suggests:

```bash
composer require phpseclib/phpseclib
```

Without it, a run throws `TrackingFeedDependencyMissing` and sends nothing.

### Tracking feed setup

Austrian Post sets up the account with your public key and gives you the username. The login uses this key only: no password, no SSH agent, no other key.

```dotenv
PLC_TRACKING_FEED_USERNAME=
PLC_TRACKING_FEED_PRIVATE_KEY=/path/to/the/private/key
PLC_TRACKING_FEED_PRIVATE_KEY_PASSPHRASE=
PLC_TRACKING_FEED_HOST_KEY_FINGERPRINT=SHA256:...
PLC_TRACKING_FEED_KEY_EXPIRES_AT=2027-06-30
```

| Variable | Key under `post-plc.tracking_feed` | Default |
|---|---|---|
| `PLC_TRACKING_FEED_HOST` | `host` | `mft.post.at`. An IP address is rejected: Austrian Post requires the DNS name. |
| `PLC_TRACKING_FEED_PORT` | `port` | `22` |
| `PLC_TRACKING_FEED_USERNAME` | `username` | none: the feed is not configured |
| `PLC_TRACKING_FEED_PRIVATE_KEY` | `private_key` | none: the path of the private key file |
| `PLC_TRACKING_FEED_PRIVATE_KEY_PASSPHRASE` | `private_key_passphrase` | none: the key has no passphrase |
| `PLC_TRACKING_FEED_HOST_KEY_FINGERPRINT` | `host_key_fingerprint` | none: the feed is not configured |
| `PLC_TRACKING_FEED_KEY_EXPIRES_AT` | `key_expires_at` | none. The date the key expires at Austrian Post, as `Y-m-d`. |
| `PLC_TRACKING_FEED_DIRECTORY` | `directory` | `.`, the directory you land in after the login |
| `PLC_TRACKING_FEED_TIMEOUT` | `timeout` | `30` seconds, for the connection and for each SFTP request |
| `PLC_TRACKING_FEED_CONNECTION_INTERVAL` | `connection_interval` | `60` seconds, at least `60` |
| `PLC_TRACKING_FEED_CACHE_STORE` | `cache_store` | none: the default cache store |
| none | `maintenance_windows` | Sunday 15:00 to 17:00, Vienna time |

Without a username, a private key or a host key fingerprint, `isConfigured()` is `false`, and `run()` throws `TrackingFeedNotConfigured` with the missing keys. The values follow the same rules as the PLC settings: a blank value counts as unset.

The host key fingerprint ties the connection to Austrian Post's server: the fetcher compares it with the key the server presents and logs in only when they match. Take it from a connection you made yourself. Connect once by hand from the server that will run the job, with your key:

```bash
sftp -i /path/to/the/private/key your-username@mft.post.at
```

`sftp` shows the fingerprint and asks whether to trust the host. Compare the fingerprint with the one Austrian Post gives you, if they gave you one; then answer `yes`. `sftp` saves the host key in `~/.ssh/known_hosts`. Print its fingerprint with:

```bash
ssh-keygen -lf ~/.ssh/known_hosts -F mft.post.at
```

Copy the `SHA256:...` part into `PLC_TRACKING_FEED_HOST_KEY_FINGERPRINT`. Do not take the fingerprint from a tool that asks the server for its key without logging in: it would trust whatever answers.

`$fetcher->keyExpiresInDays()` returns the days until `key_expires_at`, negative once it has passed, or `null` without a date. Check it in a scheduled job, so you can order a new key in time.

### The rules of the feed

Austrian Post locks the account after five failed logins and allows few connections. The fetcher keeps to these rules and refuses a run, without connecting, when it would break one:

1. **One connection attempt per minute.** Every attempt counts, including failed ones. A run within 60 seconds of the last attempt throws `TrackingFeedThrottled`; `$retryAfter` holds the seconds to wait. `connection_interval` can be longer, never shorter.
2. **One connection at a time.** A run holds a lock while it is connected. A second run meanwhile throws `TrackingFeedLocked`. The lock is released even when the run fails.
3. **One login per run.** A run connects once and logs in once. It never reconnects and never retries.
4. **A refused key blocks the feed.** When Austrian Post refuses the key, the run throws `TrackingFeedAuthenticationRefused`, and every later run throws `TrackingFeedBlocked`, until you check the username and the key and run `php artisan post-plc:tracking-feed:unblock`. The block does not expire, so a wrong key cannot use up the five logins.
5. **No connection in the maintenance window.** On Sundays from 15:00 to 17:00, Vienna time, a run throws `TrackingFeedInMaintenanceWindow`; `$until` holds the end. Configure other windows under `maintenance_windows`, as `['day' => 'sunday', 'from' => '15:00', 'until' => '17:00']`; `[]` has none.
6. **Only feed files.** A run downloads only files named `POSTTRACK_<debtor>_<YYYYMMDDhhmmss>_TE.xml` or `POSTAG_<debtor>_<YYYYMMDDhhmmss>_TE.xml`, the extension in any case, oldest first by the timestamp in the name, whatever the prefix. The live feed sends `POSTTRACK_`; `POSTAG_` is the name in Austrian Post's description. A run leaves every other file on the server and lists it in the result.

The last attempt, the blocked state and the lock are in the cache store `cache_store`. With several servers, use a store that they share. `php artisan cache:clear` flushes the default store, which removes the blocked state as well: a run after a flush logs in again with a key Austrian Post refused. Use a store for the feed that is not flushed, or bind your own `TrackingFeedState`, for example one that keeps the state in the database.

The fetcher deletes nothing. Austrian Post removes a file from the server once it is downloaded.

### Running the feed

`run()` takes a callback. It downloads the first file, calls the callback with it, then downloads the next one:

```php
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\DownloadedFeedFile;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\TrackingFeedFetcher;
use Illuminate\Support\Facades\Storage;

$result = app(TrackingFeedFetcher::class)->run(function (DownloadedFeedFile $file): void {
    Storage::disk('local')->put('tracking-feed/'.$file->name(), $file->contents());

    ProcessTrackingFeedFile::dispatch($file->name());
});

$result->downloaded; // the names handed to the callback, in order
$result->ignored;    // the names on the server that are not feed files
$result->milliseconds();
```

Save the file first, and parse it after. Austrian Post removes a downloaded file, so the copy you save is the only one. `DownloadedFeedFile` has `name()`, `contents()`, `size()` in bytes and `downloadedAt()`; the fetcher does not parse it.

When the callback throws, the run stops, disconnects and throws `TrackingFeedCallbackFailed`. Its `$feedFile` holds the file with its contents, and the callback's exception is the previous one. Save the file from there. When a download fails, the run stops and throws `TrackingFeedDownloadFailed` with the `$remoteName`; check on the server whether the file is still there. Both have `$downloaded`, the files handed over before.

Run it from the scheduler, for example every hour at minute 17:

```php
// routes/console.php
use Illuminate\Support\Facades\Schedule;

// StoreTrackingFeedFile: your invokable class with the callback above.
Schedule::call(fn () => app(TrackingFeedFetcher::class)->run(new StoreTrackingFeedFile))
    ->name('post-plc-tracking-feed')
    ->hourlyAt(17)
    ->withoutOverlapping()
    ->onOneServer();
```

`withoutOverlapping()` and `onOneServer()` keep a second run from starting at all; the fetcher's own lock and interval apply as well.

### Tracking feed errors

Each refusal and failure has its own exception, all of them a `TrackingFeedException`:

| Exception | What happened | Connected? |
|---|---|---|
| `TrackingFeedNotConfigured` | A setting is missing, or the private key cannot be read with the passphrase | no |
| `TrackingFeedDependencyMissing` | `phpseclib/phpseclib` is not installed | no |
| `TrackingFeedBlocked` | A refused key blocked the feed; see rule 4 | no |
| `TrackingFeedInMaintenanceWindow` | It is the maintenance window | no |
| `TrackingFeedLocked` | Another run is connected | no |
| `TrackingFeedThrottled` | The last attempt is too recent | no |
| `TrackingFeedConnectionFailed` | Connecting, logging in or listing the directory failed. A failure while logging in does not block the feed. | yes |
| `TrackingFeedHostKeyMismatch` | The server presented another host key, or one that could not be verified. The run disconnects without logging in. | yes |
| `TrackingFeedAuthenticationRefused` | Austrian Post refused the key; the feed is blocked. `$blockRecorded` is `false` when the blocked state could not be saved. | yes |
| `TrackingFeedDownloadFailed` | A download failed | yes |
| `TrackingFeedCallbackFailed` | The callback threw | yes |

The messages never contain the passphrase, the key or the contents of a file.

### Reading a feed file

```php
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\TrackingFeedParser;

$file = app(TrackingFeedParser::class)->parse(Storage::disk('local')->get('tracking-feed/'.$name));

foreach ($file->events() as $event) {
    $event->IdentCode;           // "1012345500000000000016"
    $event->EventTimestamp;      // CarbonImmutable
    $event->ParcelEventTypeCode; // "ZU"
    $event->dedupeKey();         // to recognize an event you have already stored
}
```

A file has one or more `batches`, each a `TrackingFeedBatch` with the header fields (`DebitorPayer`, `Customer`, `CreationDate`, `EventCount`, `TrackingVersion`) and its `events`. `DebitorPayer` and `Customer` are `null` when empty, as Austrian Post sends them in a file without events; the debtor number is also in the file name. `events()` returns the events of all batches, and `isEmpty()` is `true` for a file without events: Austrian Post sends a file with only the header when nothing happened.

`TrackingFeedEvent` has every field of the file, with the names Austrian Post uses: `ParcelEventId`, `IdentCode`, `ReferenceIdentCode`, `ReferencedParcelIdentCode`, `ColliRefNr`, `CustomerNumber`, `CustomerShipmentNr`, `ShpRefNr`, `CostCenterRefNr`, `AlternativeRefNr`, `EventTimestamp`, `EventCountry`, `EventPostalCode`, `EventCity`, `BranchKey`, `ParcelEventTypeCode`, `ParcelEventReasonCode`, `ShipmentState`, `Weight`, `ConsigneeName`, `Remark`, `SAPOrderNr` and `SAPInvoiceNr`. An empty value is `null`. The codes are strings, `ParcelEventId` is an `int`, and `Weight` is a decimal string such as `"2.050"`. Dates are read as in the tracking web service: in `post-plc.timezone` without an offset. `extra()` returns the elements the package does not know, so a new field Austrian Post adds is not lost.

`dedupeKey()` is the `ParcelEventId`, or, without one, a hash of the parcel number, the time, the type and the reason code.

The parser throws `InvalidTrackingFeedFile` when the file cannot be trusted: it is not well-formed XML or was cut off, it has a DOCTYPE, a required field is missing, a value has the wrong type, `TrackingVersion` is not `2`, or `EventCount` in a header does not match the events. The message gives the position, such as `batch 1, event 37: missing IdentCode`, never the contents. The parser loads nothing over the network.

### Faking the tracking feed

`TrackingFeedFetcher::fake()` replaces the fetcher in the container. It needs no configuration and no phpseclib:

```php
$feed = TrackingFeedFetcher::fake([
    'POSTTRACK_0000000000_20261215104009_TE.xml' => $xml,
]);

// ... run the code that runs the feed ...

$feed->assertHandedOver('POSTTRACK_0000000000_20261215104009_TE.xml');
```

The fake hands each queued file to the callback once, in the order you queued them. Like `ParcelTracker::fake()`, it applies none of the rules: to test how your code handles a refusal, queue the exception.

| Method | Behavior |
|---|---|
| `queueFile($name, $contents)` | Queues a file. The name must be a feed file name, with `POSTTRACK_` or `POSTAG_`. |
| `queueException($exception)` | The run that reaches it throws it; the files after it wait for the next run. |
| `ignore(...$names)` | Lists the names in the result as ignored. |
| `keyExpiresIn($days)` | The value of `keyExpiresInDays()`. |
| `assertRan(?$times)`, `assertNotRan()`, `assertHandedOver($name)` | PHPUnit assertions. |

An exception of the callback is wrapped in `TrackingFeedCallbackFailed`, as the fetcher does. `$feed->runs` holds the result or the exception of each run.

## Testing your application

`LaravelPostPlc::fake()` replaces the PLC transport, like `Http::fake()`. Every call is recorded and gets a configured response; nothing is sent to PLC. A response is what `SoapClient` would return, as an array or object:

```php
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Facades\LaravelPostPlc;

$plc = LaravelPostPlc::fake([
    'ImportShipmentResult' => ['ColloRow' => [
        ['ColloCodeList' => ['ColloCodeRow' => [['Code' => '1000000000000000000001', 'NumberTypeID' => 213]]]],
    ]],
    'pdfData' => base64_encode('%PDF-1.4'),
]);

// ... run the code that creates the shipment ...

$plc->assertSent(ServiceMethods::ImportShipment, fn (array $payload): bool => $payload['row']['Number'] === 'ORDER-42');
$plc->assertSentCount(1);
```

`fake()` binds the fake into the container and forgets the scoped client, `AllowedServicesResolver`, `ReturnShipmentFactory`, `ReturnLabelService` and `PostPlcShippingAdapter`. Clients built by the container resolve the transport for every call, so the fake also reaches clients, adapters and services resolved before `fake()`, including `forProfile()` clients. A transport passed to the constructor, as in `new LaravelPostPlc(transport: $transport)`, is not replaced.

`fake()` returns a `Testing\FakePlcTransport`. You can also construct one and pass it to `new LaravelPostPlc(transport: $fake)`:

| Method | Behavior |
|---|---|
| `responding($response)` | Every call returns `$response`. `fake($response)` and `new FakePlcTransport($response)` do the same. |
| `sequence($first, $second, ...)` | Calls return the responses in order; an exception in the list is thrown; a call after the last one throws `LogicException`. |
| `using(fn (ServiceMethods $method, array $payload) => [...])` | Computes each response. `fake($callable)` does the same. |
| `failing(new PlcRequestException(...))` | Every call throws the exception, like a failed call. |
| `calls` | The recorded calls: `location`, `method`, `payload`. |
| `assertSent($method, ?$payloadCheck)`, `assertSentCount($count)`, `assertNothingSent()` | PHPUnit assertions, usable in Pest and PHPUnit tests. |

Without a response, `fake()` returns `[]` for every call. A faked shipment-creating call needs a response with a tracking code, as in the example above: the shipping adapter and `ReturnLabelService` treat a response without one as a shipment that may exist and throw `PlcResponseException`.

Write fake responses in the shape production returns. `SoapClient` uses `SOAP_SINGLE_ELEMENT_ARRAYS`, so every list is an array of items, even with one item: `'ColloRow' => [[...]]` and `'ColloCodeRow' => [[...]]`, not `'ColloRow' => [...]`.

## Package development

```bash
composer test
composer analyse
composer format:test
```

The tests use Pest and replace the SOAP boundary through `PlcTransport`. The contract tests in `tests/Contract` run requests and responses through a real `SoapClient` on the bundled WSDL. `vendor/bin/pest --group=live` compares the bundled WSDL with the one PLC serves; the `live-drift` workflow runs it every Monday.

## Changelog

See [CHANGELOG](CHANGELOG.md) for changes and [UPGRADING](UPGRADING.md) for upgrade steps.

## License

The MIT License (MIT). See [LICENSE.md](LICENSE.md).
