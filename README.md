# Laravel Post PLC

A Laravel integration for the Austrian Post Label Center (Post Label Center / PLC), built on Spatie's Laravel package conventions.

[![Latest Version on Packagist](https://img.shields.io/packagist/v/alexanderpoellmann/laravel-post-plc.svg?style=flat-square)](https://packagist.org/packages/alexanderpoellmann/laravel-post-plc)
[![GitHub Tests Action Status](https://img.shields.io/github/actions/workflow/status/alexanderpoellmann/laravel-post-plc/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/alexanderpoellmann/laravel-post-plc/actions?query=workflow%3Arun-tests+branch%3Amain)
[![GitHub Code Style Action Status](https://img.shields.io/github/actions/workflow/status/alexanderpoellmann/laravel-post-plc/fix-php-code-style-issues.yml?branch=main&label=code%20style&style=flat-square)](https://github.com/alexanderpoellmann/laravel-post-plc/actions?query=workflow%3A"Fix+PHP+code+style+issues"+branch%3Amain)
[![Total Downloads](https://img.shields.io/packagist/dt/alexanderpoellmann/laravel-post-plc.svg?style=flat-square)](https://packagist.org/packages/alexanderpoellmann/laravel-post-plc)

## PLC documentation

The official API description and example requests, responses, and labels can be downloaded from Austrian Post's [Post Label Center documentation downloads](https://www.post.at/g/c/post-labelcenter-dokumente).

The package models the PLC API v2.0 contract (26 February 2025) with all 14 service methods, and the products, additional services and lists of Post's current mapping file (`PLCMapping.xlsx`, published November 2026 and still labelled 2.0): 21 products, plus Paket Kompakt (`17`), which PLC offers but the file does not list yet, and 53 additional-service codes. The file also lists `047` Vertragssendung persönlich, which Post discontinued at the end of 2020; it has no enum case. Legacy product constants from earlier PLC documentation remain available for existing customer contracts.

Austrian Post PLC documentation: https://www.post.at/g/c/post-labelcenter-dokumente

## Installation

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

`PLC_CLIENT_ID` and `PLC_ORG_UNIT_ID` are whole numbers and `PLC_ORG_UNIT_GUID` is a GUID, as Post's schema declares them; a value with another format throws `InvalidPlcConfiguration` when the configuration loads (see [Multiple PLC accounts / profiles](#multiple-plc-accounts--profiles)). `PLC_IDENTIFIER` is optional (see below).

The legacy `services.post-plc` configuration remains supported as a fallback.

### Endpoints, WSDL and timeouts

```php
// config/post-plc.php
'endpoints' => [
    'production' => env('PLC_ENDPOINT', 'https://plc.post.at/Post.Webservice/ShippingService.svc/secure'),
    'sandbox' => env('PLC_SANDBOX_ENDPOINT', 'https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc/secure'),
],

'soap' => [
    // null: the WSDL bundled with the package. Otherwise a local path or URL.
    'wsdl' => env('PLC_WSDL'),
    'connect_timeout' => (int) env('PLC_CONNECT_TIMEOUT', 10),
    'timeout' => (int) env('PLC_TIMEOUT', 60),
    'trace' => (bool) env('PLC_TRACE', false),
],
```

- **Endpoints** are the PLC service addresses; `PLC_SANDBOX` selects one. They are sent as `SoapClient`'s `location`. A profile can override them with its own `endpoints`. An empty value, a value that is not an `http` or `https` URL with a host, and a WSDL or XSD address (`?wsdl`, `?singleWsdl`, `?wsdl=…`, `?xsd=…`) are rejected with `InvalidPlcConfiguration` when the configuration loads.
- **WSDL:** the package ships Post's WSDL and XSDs in `resources/wsdl/` and loads them locally, so no schema is downloaded from Post at runtime. Set `PLC_WSDL` to a path or URL to use another copy, for example `https://plc.post.at/Post.Webservice/ShippingService.svc?wsdl`. A relative path is resolved against the application's base path.
- **Timeouts** are in seconds. `connect_timeout` limits the connection to Post; `timeout` limits the wait for Post's response (it sets `default_socket_timeout` for the duration of the call). Creating a shipment can take several seconds, so do not set `timeout` too low: a timeout after Post received the request can leave a shipment you do not know about (outcome `Unknown`, see [Errors and recovery](#errors-and-recovery)). Connections are kept alive, so a long-running worker can reuse a connection that Post has closed in the meantime; when that close races a request, the call fails with "Error Fetching http headers" and is reported as `Unknown` as well.
- **Trace:** with `PLC_TRACE=true`, `PlcResponse` and `PlcRequestException` carry the raw request and response XML. The XML contains your credentials and the label data, so enable it only for debugging and do not log it unfiltered. Without it, the raw answer to a shipment-creating call is still kept when it cannot be decoded (see [Errors and recovery](#errors-and-recovery)).

`soap.*` applies to all profiles. The `SoapClient` is created by the `SoapClientFactory` contract (`DefaultSoapClientFactory` by default, which builds the package's `PlcSoapClient` with `SOAP_SINGLE_ELEMENT_ARRAYS` and keep-alive; the bundled WSDL is cached in memory only, a configured `PLC_WSDL` in memory and on disk). Bind your own implementation to change the client options. Return a `PlcSoapClient` from it, or a subclass: with a plain `SoapClient` the package cannot tell whether a failed request reached Post (see [Errors and recovery](#errors-and-recovery)).

## Shared shipping contracts

`PostPlcShippingAdapter` implements `Carrier` and `CreatesShipments` from `alexanderpoellmann/shipping-contracts`. Its carrier identifier is `post-plc`. Select the Austrian Post product on the adapter; the shared shipment contains only addresses, parcels, a reference and an optional shipping date. The adapter requires the reference (see below).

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
    $trackingNumber->value;   // Post's parcel number, preserving leading zeros.
    $trackingNumber->aliases; // The parcel's other codes, e.g. a partner carrier's code.
}

foreach ($result->labels as $label) {
    $label->contents; // Decoded PDF bytes or raw ZPL text.
    $label->mimeType;
    $label->trackingNumber; // Null for a document covering multiple parcels.
}
```

`forProduct()` also accepts a native `ProductCode` or string. Both `forProduct()` and `withPrinter()` return new adapters, so a configured instance can be reused without changing the container's default adapter. Printer configuration remains PLC-specific:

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

The adapter supports PDF, ZPL2 and None through `ImportShipment`. JPEG, GIF and PNG require the native `ImportShipmentReturnImage` workflow and are rejected by this adapter. PDF is decoded from PLC's base64 response; ZPL remains raw text. A response with both PDF and ZPL data returns both documents.

The adapter returns one `TrackingNumber` per parcel that has at least one collo code. Its `value` is Post's own parcel number, the code with `NumberTypeID` `213`, which is the barcode on Post's domestic labels. Every other non-empty code of the same parcel is in `aliases`, in the order of Post's answer. For example, Post's answer for product 45 to Germany lists the partner's parcel code (`NumberTypeID` `122201`, printed as the main barcode of the partner network) before Post's `213` code: the `213` code is the `value` and the partner's code is the alias. A parcel without a `213` code gets its first non-empty code as the `value` and the rest as aliases. Parcels without codes get no tracking number. Documents are associated with a tracking number only when the response contains exactly one parcel and one tracking number.

Weights are converted from grams to kilograms. Dimensions are rounded up from millimeters to whole centimeters. The shipping date maps to `ShippingDateTimeFrom`, converted to Austrian local time and sent without an offset: a shipping date of `2026-09-25 10:30:00 UTC` is sent as `2026-09-25T12:30:00` (see [Dates and time zone](#dates-and-time-zone)).

**The adapter requires `Shipment::$reference`.** Post's answer to `ImportShipment` carries no shipment number, and `CancelShipments` needs the `Number` the shipment was sent with, so the reference is the only handle for cancelling a shipment or looking it up in PLC later. The adapter sends it as both `Number` and `OUShipperReference1`. A missing or blank reference throws `ShipmentValidationException` with the code `shipment.reference_required`, and a reference of more than 50 characters (the limit of `Number`) with `shipment.reference_length`, before anything is sent. `ShipmentValidator::validateReference()` runs the same check on its own. PLC does not enforce unique numbers (see [Errors and recovery](#errors-and-recovery)), so use a reference that is unique in your application, such as an order or delivery ID.

The adapter runs `ShipmentValidator` before sending and throws `ShipmentValidationException` for invalid PLC input. A missing product throws `LogicException`; invalid product or printer configuration throws `InvalidArgumentException`. PLC error responses and failed calls throw `PlcRequestException`, whose `outcome` says whether the shipment may exist. When Post created the shipment but the answer cannot be read (for example invalid PDF encoding), the adapter throws `PlcResponseException`; see [Errors and recovery](#errors-and-recovery). Creation is not automatically retried. Use the native shipment API below for customs articles, additional services, return settings and other PLC fields that the shared shipment cannot express.

Laravel registers the concrete adapter as a scoped service under the shared `shipping.adapters` tag. It does not bind `Carrier` or any capability interface globally, so applications can discover both Post and DPD adapters and select the needed concrete service:

```php
foreach (app()->tagged('shipping.adapters') as $carrier) {
    $carrier->carrier();
}
```

The tagged Post adapter still needs `forProduct()` before use. For a named PLC account, use `app(PostPlcShippingAdapter::class)->forProfile('store-b')` (see [Multiple PLC accounts / profiles](#multiple-plc-accounts--profiles)).

The Post adapter does not implement `DownloadsLabels` because it returns label contents directly, or `CancelsShipments` because native PLC cancellation needs the shipment `Number` and potentially all collo codes. Tracking, standalone label creation and pickup scheduling remain outside the shared capability API.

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

`withPrinter()` uses the PLC defaults (`100x200`, `2xA5inA4`, PDF/UTF) unless overridden.

Return settings say what Post does with a shipment it cannot deliver. `returnMode(ReturnOptions $option, ?int $days = null)` sets the return option (Rücksendeoption), sent as `ReturnOptionID`: `Instant`, `AfterDays` (with the days, sent as `ReturnDays`) or `Obsolete`. `returnPath(ReturnPaths $path)` sets the return route (Rücksendeweg), sent as `ReturnModeID`: `LandSea` or `Air`:

```php
$shipment->returnMode(ReturnOptions::AfterDays, 5)->returnPath(ReturnPaths::Air);
```

### Dates and time zone

PLC expects dates as `xs:dateTime` in Austrian local time without an offset, for example `2026-12-09T13:00:00`. The package sends every date in this form: `ShippingDateTimeFrom` and `ShippingDateTimeTo` (`shippingWindow()`), `ShipmentDocumentEntry` `DocumentDate` and the pickup `PickupDateTimeWindow` `Date`.

- `DateTimeInterface` values are converted to the configured time zone.
- Strings are accepted as `Y-m-d` (midnight), `Y-m-d H:i`, `Y-m-d H:i:s`, `Y-m-d\TH:i` or `Y-m-d\TH:i:s`. Without an offset they are taken as local time and are not converted. Fractional seconds are dropped. A trailing `Z` or `±HH:MM` makes the value convert to the configured time zone.
- Anything else, such as `tomorrow`, `09.12.2026` or `2026-02-30`, is kept unchanged and reported by the validators (`shipment.datetime_format`; for the pickup `Date`, Post's `10089`). `ShipmentValidator` also reports `shipment.shipping_window` when `ShippingDateTimeTo` is earlier than `ShippingDateTimeFrom`.

The time zone defaults to `Europe/Vienna` and can be changed with `PLC_TIMEZONE` (`post-plc.timezone`). It applies to all profiles. An unknown identifier throws `InvalidPlcConfiguration` when the first date is formatted. `PlcDateTime::format()` is available for your own values:

```php
use AlexanderPoellmann\LaravelPostPlc\Support\PlcDateTime;

PlcDateTime::format(new DateTimeImmutable('2026-12-09 12:00:00', new DateTimeZone('UTC'))); // 2026-12-09T13:00:00
PlcDateTime::format('2026-12-09 13:00');                                                    // 2026-12-09T13:00:00
```

`DocumentDate` and the pickup `Date` accept `DateTimeInterface` when the DTO is created with `from()` (for example `PickupDateTimeWindowRow::from(['Date' => $date, ...])`); the constructor accepts strings only, which are not normalised.

## Validate before sending

`ShipmentValidator` performs deterministic PLC preflight validation and returns all detected incompatibilities at once:

```php
use AlexanderPoellmann\LaravelPostPlc\Validation\ShipmentValidator;

$validation = app(ShipmentValidator::class)->validate($shipment);
$validation->throwIfInvalid();
```

Local validation covers documented address lengths, domestic/international route scope for known products, contact requirements, incompatible delivery features, weights, return settings, COD/insurance data, German branch handling and customs/article rules.

Each `ValidationError` has a `code`, a `path` and a `message`. Where Post's mapping file (sheet "Fehlercodes") has a code for the rule, `code` is Post's number without the `SN#` prefix, for example `10038` for Post's `SN#10038`; `$result->has('10038')` checks for it. Other rules use the package's own codes. `ShipmentValidator` and `PickupOrderValidator` report these Post codes:

| Code | Rule | Post's text |
|---|---|---|
| `10008` | A `ColloCodeRow` in a request's `ColloCodeList` needs a `Code` | row 10 |
| `10030` | Wunsch-Postfiliale (`052`) needs the recipient's phone or e-mail | Fehlercodes row 32 |
| `10032` | Wunsch-Abholstation (`053`) needs the recipient's phone or e-mail | row 34 |
| `10037` | Cash on delivery: `Value3` must be IBAN, BIC and holder, separated by pipes | row 39 |
| `10038` | Cash on delivery (`006`, `022`): a positive amount, at most EUR 25,000.00 | row 40 |
| `10039` | Value shipment (`011`): at most EUR 10,000.00 | row 41 |
| `10044` | Sender or recipient must be in Austria | row 46 |
| `10048` | Wunsch-Zeitfenster (`118`) needs Wunsch-Tag (`143`) | row 50 |
| `10051` | Persönlich (`045`) and Wunsch-Abholstation (`053`) cannot be combined | row 53 |
| `10052` | Cash on delivery and Wunsch-Abholstation (`053`) cannot be combined | row 54 |
| `10056` | The product is not usable for the destination (route scope, or not returned by `GetAllowedServicesForCountry`) | row 58 |
| `10070` | Next Day (`65`) needs the recipient's phone and e-mail | row 72 |
| `10071` | Same Day (`64`) with Fresh (`116`) needs the recipient's phone and e-mail | row 73 |
| `10074` | Customs: the sender's phone or e-mail | row 76 |
| `10075` | Customs: the recipient's phone or e-mail | row 77 |
| `10076` | Customs: every parcel needs an article, and goods need their mandatory fields | row 78 |
| `10077` | Customs: all articles in one currency | row 79 |
| `10079` | Customs: HS tariff number of 6 to 10 digits | row 81 |
| `10081` | The service is not offered for the product (`GetAllowedServicesForCountry`) | row 83 |
| `10089` | Pickup: `PickupDateTimeWindow` needs `Date` in the PLC date format, `TimeFrom` and `TimeTo`; each field is reported on its own path | row 91 |
| `10090` | Pickup: `NumberOfPackages` a positive whole number, no empty entry in `ShipmentNumberList` | row 92 |
| `10093` | Pickup: `SecurePickupLocationTypeID` set for `Secure` only | row 95 |
| `10094` | Pickup: `OtherSecurePickupLocation` for location type 6 ("Other") | row 96 |
| `10096` | Pickup: terms and conditions accepted | row 98 |
| `10097` | Customs: article value greater than 0 | row 99 |
| `10098` | Wertpaket Premium (`97`): at most one parcel | row 100 |
| `10099` | Wertpaket Premium (`97`): the recipient's e-mail | row 101 |

Rows refer to sheet "Fehlercodes" of Post's `PLCMapping.xlsx`. The EUR limits of `10038` and `10039` are checked when the currency (`Value2`) is `EUR`. Phone numbers and e-mail addresses are only checked for presence. Package codes for value rules include `feature.amount_required`, `feature.currency_required`, `feature.value_required`, `feature.date_format` (PostPay's order date, `Y-m-d`) and `feature.value_too_long`.

`ReturnLabelService` also reports `shipment.credentials_mismatch` when the row's `ClientID`, `OrgUnitID` or `OrgUnitGuid` differ from the profile the service sends with. The message names the field, never the value.

The PLC service remains authoritative for rules that depend on the active customer setup, postcode, current Austrian Post configuration or contract-specific server logic.

## Customer-specific products and features

Use PLC's `GetAllowedServicesForCountry` as the live capability catalog:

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

Capability discovery is cached by PLC account, endpoint and countries by default. Configure `post-plc.capabilities.cache.ttl`, refresh the cached result with `forCountries('DE', fresh: true)`, or invalidate a country with `forget('DE')`. A PLC discovery error throws `PlcRequestException` and is never cached as an empty catalog.

`Contract` is exposed as PLC metadata (`contractProduct`); the package does not interpret it as proof that a commercial product is contracted for the customer.

### Merchant product policy

Applications often need to hide a subset of products/features even when PLC returns them. Configure this separately from PLC's live capability result:

```php
// config/post-plc.php
'capabilities' => [
    'policy' => [
        'enabled_products' => ['10', '45'],
        'disabled_products' => [],
        'disabled_features' => [
            '*' => ['006'],      // disable COD globally
            '45' => ['054'],     // disable sender info on this product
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

This keeps three concerns separate: what PLC currently offers, what the merchant enables, and what the shipment validator allows for a concrete shipment.

## Forward-compatible product and feature codes

Enums cover every product and additional service in Post's current mapping file, but the wire boundary is intentionally not limited to enums. If Austrian Post introduces a new code before this package is released again, pass it through `ProductCode`, `FeatureCode`, or a raw string:

```php
use AlexanderPoellmann\LaravelPostPlc\ValueObjects\ProductCode;

$shipment = (new Shipment)
    ->using(ProductCode::from('NEW-PRODUCT'))
    ->to($to)
    ->get();

FeatureRow::make('999', 'value');
```

Known codes remain available through `PostProductCodes` and `Features`. `PostProductCodes::apiValue()` preserves leading-zero codes such as `01` and `04`.

## Return labels

The package exposes the PLC return workflow as a first-class service instead of requiring callers to manually choose SOAP method names.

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

For an Austrian sender and Austrian return recipient, the factory defaults to `Retourpaket` (`28`) and a PDF printer. The service validates the shipment before sending it. A response with an `errorCode` throws `PlcRequestException` (outcome `Unknown` when it also carries tracking codes or shipment documents); a response that cannot be read throws `PlcResponseException` (see [Errors and recovery](#errors-and-recovery)).

### QR / paperless domestic return

```php
$result = app(ReturnLabelService::class)->createQr($returnShipment);

$qrPngBase64 = $result->qrCode;
$code128Base64 = $result->code128;
```

This uses `ImportShipmentAndGenerateBarcode`. PLC API v2.0 documents QR generation for Retourpaket National and Paketmarken. Shipments with `FeatureRow::businessParcelStamp()` can also use `createQr()`.

### Create a return from an outbound shipment

```php
$returnShipment = app(ReturnShipmentFactory::class)->fromOutbound(
    outbound: $originalShipment,
    returnRecipient: $warehouseAddress,
);
```

The original recipient becomes the return sender. For international returns the factory deliberately requires an explicit product because PLC currently documents two international return variants (`04`, `63`) and the correct choice depends on the customer contract/workflow:

```php
use AlexanderPoellmann\LaravelPostPlc\Enums\PostProductCodes;

$returnShipment = app(ReturnShipmentFactory::class)->fromOutbound(
    $originalShipment,
    $warehouseAddress,
    PostProductCodes::RetourpaketInternational,
    parcels: [(new \AlexanderPoellmann\LaravelPostPlc\Classes\Collo)->weight(1.2)->get()],
);
```

Supply the return parcel weights explicitly; outbound tracking codes and contents are not copied. Returns across a customs border also need the appropriate article data and sender/recipient contacts.

## Multiple PLC accounts / profiles

The top-level configuration still represents the default account. Multi-store or multi-tenant applications can define named profiles:

```php
// config/post-plc.php
'profiles' => [
    'store-b' => [
        'client_id' => env('PLC_STORE_B_CLIENT_ID'),
        'org_unit_id' => env('PLC_STORE_B_ORG_UNIT_ID'),
        'org_unit_guid' => env('PLC_STORE_B_ORG_UNIT_GUID'),
        'identifier' => 'Store B',
        'sandbox' => false,
    ],
],
```

**A profile defines its credentials itself, all three.** `client_id`, `org_unit_id` and `org_unit_guid` must be set and non-empty in the profile; they are never taken from the top-level settings or from `services.post-plc`. A profile without one of them throws `InvalidPlcConfiguration` when it is loaded, naming the profile and the missing keys, for example `PLC profile [store-b] does not define org_unit_guid.` A profile that silently used the default account's GUID with its own client ID would be rejected by Post (`SN#10005`). `identifier`, `sandbox` and `endpoints` may be left out of a profile; they then come from the top-level settings:

| Key | Profile | Top level | Legacy | Otherwise |
|---|---|---|---|---|
| `client_id`, `org_unit_id`, `org_unit_guid` | required | – | – | `InvalidPlcConfiguration` |
| `identifier` | `identifier` | `post-plc.identifier` | `services.post-plc.identifier` | `null` |
| `sandbox` | `sandbox` | `post-plc.sandbox` | `services.post-plc.sandbox` | `false` |
| `endpoints.production`, `endpoints.sandbox` | `endpoints.*` | `post-plc.endpoints.*` | – | Post's service addresses |

The top-level configuration (no profile) reads `client_id`, `org_unit_id` and `org_unit_guid` from `post-plc.*`, falling back to `services.post-plc.client-id`, `org-unit-id` and `org-unit-guid`. Empty top-level credentials are allowed: `isConfigured()` is then `false`, and `assertConfigured()` throws.

**Formats.** Every configuration, top-level or profile, is checked when it is built:

| Key | Format (PLC schema) |
|---|---|
| `client_id`, `org_unit_id` | `xs:int`, positive: digits only, 1 to 2147483647 |
| `org_unit_guid` | `ser:guid`: hexadecimal digits in groups of 8-4-4-4-12, either case |
| `identifier` | at most 15 characters |

A malformed non-empty value throws `InvalidPlcConfiguration` naming the key and the profile (or the top-level configuration), never the value. Without this check, `SoapClient` would send a non-numeric ID as `0`.

**`identifier` is optional.** It is sent as `CustomerProduct`, which Post's workbook calls "Kunden System Information" (for example `ERP SYS XXX V3.35`), at most 15 characters. When no identifier is configured, `CustomerProduct` is not sent and `getIdentifier()` returns `null`. The application name is not used as a default.

**Services for a profile.** The client and every service have `forProfile(string|PlcConfiguration $profile)`. It returns a new instance whose client sends with the profile's credentials to the profile's endpoint; the instance it is called on is not changed:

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

The returned client has independent credentials and response state while reusing the configured transport. The adapter keeps its product and printer settings. `AllowedServicesResolver` caches the services of each profile separately (by endpoint and credentials). `ReturnLabelService::factory()` switches with the service, so a row built with it carries the same profile's credentials as the endpoint it is sent to. The container-resolved services use the default account: a row built for `store-b` and sent through `app(ReturnLabelService::class)` would go to the default account's endpoint, and Post would reject it, so build and send it with the same profile.

`default_profile` selects the profile used by container-resolved services. Merchant policy preferences are tried in order: the destination country, `*`, then `fallback_product`; unavailable or disabled candidates are skipped.

## PLC API v2.0 operations

The current service enum contains every operation documented by PLC API v2.0:

- `ImportShipment`
- `ImportShipmentAndGenerateBarcode`
- `ImportShipmentReturnImage`
- `ImportShipmentForce`
- `ImportAddress`
- `PerformEndOfDay` (Post answers `SN#10120` when end of day is not possible because no shipment has all its labels printed.)
- `PerformEndOfDaySelect`
- `CancelShipments`
- `GetAllowedServicesForCountry`
- `GetAvailableTimeWindowsForPickupOrder`
- `ImportPickupOrderBusiness`
- `CancelPickupOrder`
- `BuildGroupageShipment`
- `CompleteGroupageShipment`

Typed DTOs are provided for groupage rows/requests and pickup orders (`ImportPickupOrderBusiness`).

`toObject()` hydrates the answer of every operation into a DTO named after the XSD response, in `AlexanderPoellmann\LaravelPostPlc\DataTransferObjects`:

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

Response DTOs accept SOAP collection wrappers with one or multiple parcels, tracking codes and images. Their properties are nullable wherever the schema lets Post send nil, so for example `ColloCodeRow::$OUCarrierThirdPartyID` is `null` on Post's real codes. `xs:decimal` values (`Weight`, `Quantity`, `ValueOfGoodsPerUnit`, `ConsumerUnitNetWeight`), which `SoapClient` returns as strings such as `"1.2000"`, are read as numbers; a value that is not a decimal fails hydration. `toArray()` preserves the raw response structure. Printer languages include `PDF`, `ZPL2`, `JPEG`, `GIF`, `PNG` and `None`.

## Customs and importer data

API v2.0 importer and customs address fields are supported, including `OUImporterAddress`, authorized exporter identification, customs duty/tax account numbers and province codes:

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

A PLC call that does not succeed throws one of two exceptions. `PlcRequestException::$outcome` (`AlexanderPoellmann\LaravelPostPlc\Enums\PlcCallOutcome`) says what happened to the request:

| Exception | Outcome | What happened | What to do |
|---|---|---|---|
| `PlcRequestException` | `PlcCallOutcome::NotSent` | Post never received a complete request: the WSDL could not be loaded, `SoapClient` refused the request before sending it, or no connection could be made (connection refused, connect timeout, TLS handshake, invalid address). | Send it again. Nothing was carried out. |
| `PlcRequestException` | `PlcCallOutcome::Rejected` | Post answered and did not carry out the request: an `errorCode` without tracking codes or shipment documents, a SOAP `Client` fault, a fault of WCF's dispatcher for a message that never reached the operation (`DeserializationFailed`, `ActionNotSupported` or `InvalidMessage` in the namespace `http://schemas.microsoft.com/net/2005/12/windowscommunicationfoundation/dispatcher`), or HTTP 401, 403, 404, 405 or 415. | Fix the cause (`errorCode`, `errorMessage`), then send it again. A rejected import can still leave an error record in PLC; see [Error answers and error records](#error-answers-and-error-records). |
| `PlcRequestException` | `PlcCallOutcome::Unknown` | Post may have carried out the request: the connection broke or timed out after the request was sent, HTTP 408, 429 or 5xx, a SOAP `Server` fault or another fault (including WCF's `InternalServiceFault`), an answer that could not be decoded (for operations that create no shipment), or an `errorCode` that comes together with tracking codes or shipment documents. | **Look the shipment up in PLC before sending it again.** Sending it blindly can create a duplicate. |
| `PlcResponseException` | | Post answered a shipment-creating request (`ImportShipment`, `ImportShipmentAndGenerateBarcode`, `ImportShipmentReturnImage`, `ImportShipmentForce`, `CompleteGroupageShipment`), and the answer was decoded but could not be turned into DTOs or labels. The shipment exists. | **Do not retry.** A retry creates a duplicate shipment. Recover the result from the exception. |
| `PlcResponseException` | | Post answered a shipment-creating request, but `SoapClient` could not decode the answer at all (`$exception->response->result` is `null`). The shipment may exist. | **Look the shipment up in PLC before sending it again.** Recover the label and tracking codes from `$exception->response->responseXml`. |

`$exception->mayHaveCreatedShipment()` is `true` when the outcome is `Unknown` and the operation creates shipments. For other operations, an `Unknown` outcome only means the request may have been carried out.

`PlcRequestException` carries `$method`, `$outcome`, `$errorCode` and `$errorMessage` (Post's `errorCode` and `errorMessage`, or the fault code and fault string, with the `SoapFault` as `getPrevious()`), and `$response` when Post answered with an `errorCode`. With `PLC_TRACE=true`, `$requestXml` and `$responseXml` hold the XML of the failed call; a fault raised before sending carries neither.

The outcome comes from the package's `PlcSoapClient`, which `DefaultSoapClientFactory` builds. If your own `SoapClientFactory` returns a plain `SoapClient`, the package cannot tell when a fault was raised, so every `SoapFault` of the call is `Unknown`.

`PlcResponseException` carries:

- `$exception->response`: the complete `PlcResponse`. `$exception->response->result` is what `SoapClient` returned, including the label data; `$exception->response->toArray()` gives it as an array. When `SoapClient` could not decode the answer at all, `result` is `null` and `$exception->response->responseXml` holds the raw answer, even without `PLC_TRACE`.
- `$exception->trackingCodes`: every tracking code found in the answer (every `Code` below a `ColloCodeList`), collected without the DTOs, from the raw answer if necessary.
- `$exception->method` and `getPrevious()`, the error that stopped the decoding or hydration.

Its message lists the tracking codes and never contains label data, so it can be logged. It says that the shipment exists when the answer was decoded, and that it may exist (look it up in PLC first) when it could not be decoded.

```php
use AlexanderPoellmann\LaravelPostPlc\Enums\PlcCallOutcome;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcRequestException;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcResponseException;

try {
    $result = $adapter->createShipment($shipment);
} catch (PlcResponseException $exception) {
    // The shipment exists (or, if the answer could not be decoded, may exist).
    // Store what Post returned and fix the reading later; do not resend blindly.
    $order->update([
        'tracking_numbers' => $exception->trackingCodes,
        'plc_response' => $exception->response->result === null
            ? $exception->response->responseXml // the raw answer, which could not be decoded
            : $exception->response->toArray(),  // contains pdfData / zplLabelData
    ]);

    report($exception);
} catch (PlcRequestException $exception) {
    match ($exception->outcome) {
        // Nothing reached Post: send it again.
        PlcCallOutcome::NotSent => $order->update(['plc_state' => 'retry']),
        // Post refused it: correct the data, then send it again.
        PlcCallOutcome::Rejected => $order->update(['plc_state' => 'rejected', 'plc_error' => $exception->errorMessage]),
        // Post may have created it: look it up in PLC before sending it again.
        PlcCallOutcome::Unknown => $order->update(['plc_state' => 'check_in_plc']),
    };
}
```

For the label, use `pdfData` (base64) or `zplLabelData` from `$exception->response->toArray()`. The same applies to `toObject()`, `toData()`, `toArray()` and `toCollection()` for these operations, and to `ReturnLabelService::createLabel()`/`createQr()`.

`toArray()` and `toCollection()` return the raw answer without hydrating it. If you hydrate it yourself (for example `ImportShipmentResult::from($client->toArray())`), your code runs outside the package's guard: keep `getResponse()` until you are done, or use `toObject()`.

### `errorCode` and `toObject()`

`toObject()` and `toData()` are raw accessors: they hydrate whatever Post answered and do not throw on `errorCode`. The shipping adapter and `ReturnLabelService` check `errorCode` for you. If you call `ImportShipmentReturnImage`, `ImportShipmentForce` or `CompleteGroupageShipment` yourself and read the answer with `toObject()`, **check `errorCode` yourself** before you use the labels or codes. `PlcRequestException::fromErrorAnswer()` gives the package's classification of an error answer (`Rejected`, or `Unknown` when the answer also carries tracking codes or shipment documents):

```php
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcRequestException;

$response = $client->request(ServiceMethods::ImportShipmentForce, $row, asRow: true);
$result = $client->toObject();

if (filled($result->errorCode)) {
    throw PlcRequestException::fromErrorAnswer($response);
}
```

With only the response, `fromErrorAnswer()` reads `errorCode` and `errorMessage` from Post's answer. You can still pass both yourself as the second and third argument.

### Error answers and error records

These facts come from Post's PLC sandbox (`tests/Fixtures/plc/sandbox/`):

- **An error answer can carry an error label.** Post answers an import it rejects (for example `SN#10035`, "Es wurde kein korrektes Produkt gewählt.") with HTTP 200, the parcels echoed without codes, and a PDF in `pdfData` that reads "Fehler" and repeats the error. Never print `pdfData` without checking `errorCode` first. The shipping adapter and `ReturnLabelService` check it and throw `PlcRequestException` instead of returning the label.
- **Every rejected import leaves a codeless error record in PLC** under the `Number` that was sent: a shipment with its parcels but no collo code. `CancelShipments` cannot find it, with or without an empty `ColloCodeList`; Post answers `CancelSuccessful` `false` with `SN#10020` ("Es wurde keine Sendung mit den übergebenen Parametern gefunden."). Clean such records up in the PLC GUI. A corrected resend under the same number creates a second, separate record next to the error record; it does not replace it.
- **PLC does not enforce unique shipment numbers.** When you look up a shipment after an `Unknown` outcome by its number, PLC can list several records under it, for example an error record and a valid shipment. Only a record with a tracking code is a real shipment. Cancel it by `Number` together with its collo codes, which select the right record.

## Testing your application

`LaravelPostPlc::fake()` replaces the PLC transport, in the spirit of `Http::fake()`. Every call is recorded and answered without contacting Post. A response is what `SoapClient` would return, as an array or object:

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

`fake()` binds the fake into the container and forgets the scoped client, `AllowedServicesResolver`, `ReturnLabelService` and `PostPlcShippingAdapter`. Clients the container builds look up the transport for every call, so the fake also reaches clients, adapters and services resolved before `fake()`, including `forProfile()` clients. A transport passed explicitly, as in `new LaravelPostPlc(transport: $transport)`, is not replaced. `fake()` returns `AlexanderPoellmann\LaravelPostPlc\Testing\FakePlcTransport`, which you can also construct yourself and pass to `new LaravelPostPlc(transport: $fake)`:

| Method | Behaviour |
|---|---|
| `responding($response)` | Every call returns `$response`. `fake($response)` and `new FakePlcTransport($response)` do the same. |
| `sequence($first, $second, ...)` | Calls return the responses in order; an exception in the list is thrown; a call after the last one throws `LogicException`. |
| `using(fn (ServiceMethods $method, array $payload) => [...])` | Computes each response. `fake($callable)` does the same. |
| `failing(new PlcRequestException(...))` | Every call throws the exception, like a failed call. |
| `calls` | The recorded calls: `location`, `method`, `payload`. |
| `assertSent($method, ?$payloadCheck)`, `assertSentCount($count)`, `assertNothingSent()` | PHPUnit assertions, usable in Pest and PHPUnit tests. |

Write fake responses in the shape production returns. `SoapClient` uses `SOAP_SINGLE_ELEMENT_ARRAYS`, so every list is an array of items, even with one item: `'ColloRow' => [[...]]` and `'ColloCodeRow' => [[...]]`, as in the example above, not `'ColloRow' => [...]`.

## Tracking / fulfillment updates

Tracking is not a PLC SOAP operation. This package therefore does not invent a polling method on the PLC client. Austrian Post exposes tracking through separate customer interfaces/APIs; once credentials for that interface are available it should be integrated behind a separate tracking boundary so PLC label creation and carrier status synchronization remain independent.

## Testing and quality

```bash
composer test
composer analyse
composer format:test
```

The test suite uses Pest and isolates the SOAP boundary through `PlcTransport`. The contract tests in `tests/Contract` run requests and responses through a real `SoapClient` on the bundled WSDL; `vendor/bin/pest --group=live` compares the bundled WSDL with the one Post currently serves.

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for changes.

## License

The MIT License (MIT). See [LICENSE.md](LICENSE.md).
