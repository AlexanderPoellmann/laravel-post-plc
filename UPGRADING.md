# Upgrading

The package is pre-1.0, so a minor release can contain breaking changes. Each section lists what to change when moving between two versions. Newer sections come first.

## From 0.2.x to 0.3.0

### The endpoints are service addresses and use https

`post-plc.endpoints.production` and `post-plc.endpoints.sandbox` (`PLC_ENDPOINT`, `PLC_SANDBOX_ENDPOINT`, and `endpoints` in a profile) are now the PLC **service addresses**. They are sent as `SoapClient`'s `location`:

| | Before | Now |
|---|---|---|
| production | `https://plc.post.at/Post.Webservice/ShippingService.svc?wsdl` | `https://plc.post.at/Post.Webservice/ShippingService.svc/secure` |
| sandbox | `https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc?wsdl` | `https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc/secure` |

A value that still ends in `?wsdl` is not converted. It throws `InvalidPlcConfiguration` when the configuration loads, with a message that names the value and the expected form. So do an empty value, a value that is not a URL with a host, and other WSDL or XSD addresses such as `?singleWsdl`, `?wsdl=wsdl0` or `?xsd=xsd0`. Check your `.env`, a published `config/post-plc.php` and every profile's `endpoints`. If you never set these values, there is nothing to do.

Every endpoint, top level and profile, must use `https`, because every request carries your credentials and the recipient's data. Plain `http` is accepted only for `localhost`, `127.0.0.1` and `[::1]`, for example a local proxy or test server; 0.2.x accepted it for any host. Any other `http` address throws `InvalidPlcConfiguration` naming the configuration key, such as `post-plc.profiles.store-b.endpoints.production`, but not the value. A `PLC_WSDL` that is a URL follows the same rule; a local WSDL path is not affected. If a proxy in your network only speaks `http`, run it on the same host and point the endpoint at `localhost`.

### `PlcRequestException` has an outcome

In 0.2.x, `PlcRequestException` did not say whether Post carried out the request: it was thrown for error answers, and also after Post had created the shipment (invalid label data). Its new `$outcome` (`AlexanderPoellmann\LaravelPostPlc\Enums\PlcCallOutcome`) says what happened:

| Outcome | Meaning | What to do |
|---|---|---|
| `NotSent` | Post never received a complete request (WSDL not loadable, refused before sending, no connection). | Send it again. |
| `Rejected` | Post answered and did not carry it out (an `errorCode` without tracking codes or shipment documents, a WCF dispatcher fault for a message that never reached the operation, HTTP 401, 403, 404, 405 or 415, a SOAP `Client` fault to a read-only operation). | Fix the cause, then send it again. |
| `Unknown` | Post may have carried it out, whatever the operation (a timeout or broken connection after sending, HTTP 408, 429 or 5xx, a SOAP `Server` fault, a SOAP `Client` fault to an operation that is not read-only, an empty or undecodable answer, an `errorCode` that comes with tracking codes or shipment documents). | Look it up in PLC before sending it again: the shipment, the pickup order, the end-of-day closing. A read-only operation (`GetAllowedServicesForCountry`, `GetAvailableTimeWindowsForPickupOrder`) can be sent again. |

`$exception->isSafeToResend()` is `true` when the same request can be sent again as it is without being carried out twice: on `NotSent`, and on `Unknown` for a read-only operation. `$exception->mayHaveChangedState()` is `true` on `Unknown` for an operation that is not read-only: look the request up in PLC first. On `Rejected`, both are `false`: Post refused the request, which needs correcting before it is sent again. `$exception->mayHaveCreatedShipment()` is `true` for `Unknown` on the five shipment-creating operations, and implies `mayHaveChangedState()`. For the other operations, `Unknown` still means that Post may have carried out the request: a pickup may be booked, a day closed. If your code retries on every `PlcRequestException`, retry only when `isSafeToResend()` is `true`:

```php
// Before
} catch (PlcRequestException $exception) {
    $this->release(60);
}

// Now
} catch (PlcRequestException $exception) {
    if ($exception->mayHaveChangedState()) {
        // Look the request up in PLC before sending it again.
    } elseif ($exception->isSafeToResend()) {
        // NotSent, or Unknown on a read-only operation.
        $this->release(60);
    }
    // Rejected: fix the cause first; the same request is rejected again.
}
```

The constructor keeps its first three arguments and has new optional ones after them; the last is `PlcCallOutcome $outcome = PlcCallOutcome::Unknown`. Existing calls therefore report that PLC may have carried out the request: pass `outcome: PlcCallOutcome::Rejected` where the failure rules that out.

Further changes in the same direction:

- When the shipping adapter or `ReturnLabelService` receives an `errorCode` together with tracking codes or shipment documents, the `PlcRequestException` has the outcome `Unknown` and says that the shipment may exist.
- When `SoapClient` cannot decode Post's answer to a shipment-creating operation (a value the schema does not allow, a truncated or non-SOAP body), or the answer is empty, `request()` and `call()` throw `PlcResponseException` (0.2.x let the `SoapFault` of an undecodable answer through). `$exception->response->result` is then `null` and `$exception->response->responseXml` holds the raw answer, even without `PLC_TRACE`.
- A WCF dispatcher fault (`DeserializationFailed`, `ActionNotSupported` or `InvalidMessage` in the namespace `http://schemas.microsoft.com/net/2005/12/windowscommunicationfoundation/dispatcher`) is raised before the operation runs, so it is `Rejected` and `mayHaveCreatedShipment()` is `false`. The code is matched by namespace and local name, whatever its prefix. `InternalServiceFault` in the same namespace and SOAP `Server` faults are `Unknown`.
- A SOAP `Client` fault (also `Client.*`) is `Rejected` only for the read-only operations `GetAllowedServicesForCountry` and `GetAvailableTimeWindowsForPickupOrder` (`ServiceMethods::isReadOnly()`), and `Unknown` for every other operation: WCF also gives that code to a fault that the operation itself throws, possibly after it stored data. So a `Client` fault to `ImportPickupOrderBusiness`, `PerformEndOfDay` or `CancelShipments` no longer invites a resend.
- An empty answer to an operation that creates no shipment throws `PlcRequestException` with `errorCode` `PlcRequestException::EMPTY_RESPONSE` (`'EmptyResponse'`) and the outcome `Unknown` (0.2.x returned it as a response whose `result` was `null`, which looked like a success). For a read-only operation, its message says that the request only reads from Post and can be sent again. `$exception->response` holds the response with the raw answer, even without `PLC_TRACE`. A real answer, even one whose elements are all empty, is never `null`.
- With `PLC_TRACE=true`, `requestXml` and `responseXml` hold the XML of the failed call; a fault raised before sending carries neither.

### `PlcResponseException` and `PlcRequestException::$response`

Once Post has answered `ImportShipment`, `ImportShipmentAndGenerateBarcode`, `ImportShipmentReturnImage`, `ImportShipmentForce` or `CompleteGroupageShipment`, the shipment may exist. If the answer cannot be decoded, is empty, or cannot be turned into DTOs or labels, `toObject()`, `toData()`, `toArray()`, `toCollection()`, `PostPlcShippingAdapter::createShipment()` and both `ReturnLabelService` methods now throw `PlcResponseException`; for an undecodable or empty answer, `request()` and `call()` already do. The adapter and `ReturnLabelService` also throw it for an answer without an `errorCode` that carries no tracking code; 0.2.x returned such an answer as a result without tracking numbers. The exception carries the complete response and every tracking code found. Do not simply retry on it; its message says what is known (see "Errors and recovery" in the README):

- The answer was decoded and carries tracking codes and no `errorCode`: the shipment exists. Recover the label from `$exception->response`.
- Otherwise the shipment may exist: look it up in PLC before sending it again. When `SoapClient` could not decode the answer, `$exception->response->result` is `null` and `$exception->response->responseXml` holds the raw answer.
- When the decoded answer has an `errorCode`, the message names it. Check it before using `pdfData`, which may be Post's error label.

In your tests, a faked shipment-creating call needs an answer with a tracking code (see "`ricorocks-digital-agency/soap` was removed").

Invalid base64 PDF data in the adapter used to throw `PlcRequestException` with the error code `invalid_label_data`; it now throws `PlcResponseException`, because Post has already answered.

`PlcRequestException` has a new optional `$response` (`?PlcResponse`). It is set when Post answered with an `errorCode`, or with an empty body to an operation that creates no shipment. The constructor's existing three arguments are unchanged.

`ReturnLabelService::createLabel()` and `createQr()` now throw `PlcRequestException` when the response contains an `errorCode`, as the adapter does. Before, they returned the DTO and left the check to the caller.

### Return option and return route are sent in the right fields

**Breaking:** the same builder calls now send swapped IDs, which corrects the shipments. Post's `ReturnModeID` is the return route (Rücksendeweg, `ReturnPaths`), and `ReturnOptionID` is the return option (Rücksendeoption, `ReturnOptions`). The builder had them the wrong way round:

| Builder call | Sent before | Sent now |
|---|---|---|
| `returnMode(ReturnOptions::Instant)` | `ReturnModeID=1` (read by Post as route "Land-See") | `ReturnOptionID=1` |
| `returnMode(ReturnOptions::AfterDays, 5)` | `ReturnModeID=2`, `ReturnDays=5` (read as route "Luftweg") | `ReturnOptionID=2`, `ReturnDays=5` |
| `returnPath(ReturnPaths::Air)` | `ReturnOptionID=2` (read as option "nach … Tagen") | `ReturnModeID=2` |
| `returnMode(ReturnOptions::Instant)->returnPath(ReturnPaths::Air)` | `ReturnModeID=1`, `ReturnOptionID=2` | `ReturnModeID=2`, `ReturnOptionID=1` |

If you call `returnMode()` and `returnPath()` with what you mean, there is nothing to change: Post now receives it. If you swapped the arguments to get the result you wanted from Post, undo that. If you set `ReturnModeID` and `ReturnOptionID` yourself in an array or with `ShipmentRow::from()`, they are sent as given: put the route in `ReturnModeID` and the option in `ReturnOptionID`.

`ShipmentValidator` reports `shipment.return_days` when `ReturnOptionID` is `AfterDays` (`2`) and `ReturnDays` is missing or not positive. Before, it checked `ReturnModeID`.

A `ShipmentRow` built by 0.2.x and stored or queued (a queued job, a cache entry, a database column) keeps the swapped fields, and 0.3.0 sends it as given: drain such queues or rebuild stored rows before deploying 0.3.0.

### Tracking numbers of parcels with several codes

The adapter still returns one `TrackingNumber` per parcel. Its `value` is now Post's own parcel number (`NumberTypeID` `213`) and the parcel's other codes are in `TrackingNumber::$aliases`. Before, the value was the first code of the parcel. This changes the value when Post lists another code first: for product 45 to Germany, Post sends the partner's `122201` code before its `213` code, so the value used to be the partner's code and is now Post's number, with the partner's code as an alias. Domestic parcels, which carry only a `213` code, are unchanged. If you stored the partner's code as the tracking number, look it up in `aliases` (`$trackingNumber->hasAlias($code)`). `TrackingNumber::$aliases` comes with `alexanderpoellmann/shipping-contracts` `^0.1` (see "Dependencies").

### Dates are sent as `xs:dateTime` in Austrian local time

`ShippingDateTimeFrom`, `ShippingDateTimeTo`, `ShipmentDocumentEntry` `DocumentDate` and the pickup `PickupDateTimeWindow` `Date` are sent as `xs:dateTime` without an offset, such as `2026-12-09T13:00:00`, in `post-plc.timezone` (`PLC_TIMEZONE`, default `Europe/Vienna`). Before, `shippingWindow()` formatted a `DateTimeInterface` as `2026-12-09 13:00:00`, which violates Post's schema, a `DateTimeInterface` in an array payload was sent with an offset (`DATE_ATOM`), and strings, including every `DocumentDate` and pickup `Date`, were sent as given. A `DateTimeInterface`, and a string ending in `Z` or `±HH:MM`, is converted to that time zone; a string without an offset is taken as local time and is not converted. A string the package cannot read, such as `tomorrow` or `09.12.2026`, is sent unchanged and reported by the validators (`shipment.datetime_format`; for the pickup `Date`, Post's `10089`). If you converted dates to Vienna time yourself, you can pass them as they are. An unknown time zone throws `InvalidPlcConfiguration` when the first date is formatted.

### The shipping adapter requires a reference

`PostPlcShippingAdapter::createShipment()` throws `ShipmentValidationException` before sending when `Shipment::$reference` is missing or blank (`shipment.reference_required`) or longer than 50 characters (`shipment.reference_length`). Post's answer carries no shipment number, so the reference, sent as `Number`, is the only way to cancel the shipment or look it up in PLC. Pass a reference that is unique in your application:

```php
new Shipment(sender: $sender, recipient: $recipient, parcels: $parcels, reference: 'ORDER-42');
```

### Profiles no longer inherit credentials

A profile in `post-plc.profiles` must define `client_id`, `org_unit_id` and `org_unit_guid` itself, all three non-empty. Before, a missing key was taken from the top-level settings, so a profile without `org_unit_guid` silently sent the default account's GUID with its own client ID, which Post rejects (`SN#10005`). Now such a profile throws `InvalidPlcConfiguration` when it is loaded:

```text
PLC profile [store-b] does not define org_unit_guid. A profile must define client_id, org_unit_id and org_unit_guid itself, all three non-empty: credentials are never taken from the top-level configuration.
```

Add the missing credentials to every profile. `identifier`, `sandbox` and `endpoints` still fall back to the top-level settings when a profile leaves them unset or blank, and the top-level configuration still falls back to `services.post-plc.*`. An unknown profile throws `InvalidPlcConfiguration` (a subclass of the `InvalidArgumentException` thrown before).

### Credential formats are validated

`client_id` and `org_unit_id` must be digits only, from 1 to 2147483647 (`xs:int` in Post's schema), `org_unit_guid` a GUID (`ser:guid`, either case), and `identifier` at most 15 characters. A non-empty value with another format throws `InvalidPlcConfiguration` when the configuration is built, by `fromConfig()` or `new PlcConfiguration(...)`; the message names the key and the profile, not the value. Before, `SoapClient` sent a non-numeric ID as `0`. Empty top-level credentials are still allowed, and `isConfigured()` reports them. Check your `.env` for spaces, quotes or placeholders in `PLC_CLIENT_ID`, `PLC_ORG_UNIT_ID` and `PLC_ORG_UNIT_GUID`, and in every profile.

An array or object where the package expects a string, number or boolean (a credential, `identifier`, `sandbox`, an endpoint, a `soap.*` or `capabilities.cache.*` value, or a code in `capabilities.policy` or `customs.eu_country_codes`) throws `InvalidPlcConfiguration` naming the full key, such as `post-plc.profiles.store-b.client_id`, and the type it found, never the value. Before, it caused a PHP warning or error. A profile's `endpoints` must be an array.

A profile name cannot contain a dot: `config()` reads the dot as a nested key, so such a profile was never found. `fromConfig()` and `forProfile()` now say so with `InvalidPlcConfiguration`. Rename the profile, for example `store.b` to `store-b`.

`request()` and `call()` now check the credentials before every call and throw `InvalidPlcConfiguration` when `client_id`, `org_unit_id` or `org_unit_guid` is empty, before anything is sent. Before, `CancelShipments`, `PerformEndOfDay` or a pickup call on an unconfigured install went to Post, which answered with an error. The check runs before every real call, and before a call through a transport you bind or pass yourself; it is skipped under `LaravelPostPlc::fake()`, where nothing reaches Post, so your application's tests need no PLC credentials.

### Configuration values are parsed strictly

Booleans and whole numbers in the configuration are no longer cast the way PHP casts them. `sandbox` (top level and profile), `soap.trace` and `capabilities.cache.enabled` must be true or false: `true`, `false`, `1`, `0`, or one of the strings `"true"`, `"false"`, `"on"`, `"off"`, `"yes"`, `"no"`, `"1"`, `"0"`, in any case. `soap.timeout`, `soap.connect_timeout` and `capabilities.cache.ttl` must be whole numbers, such as `60`, `"60"` or `" 60"` (`"60.0"` and `"060"` are refused), and the two timeouts at least 1. Any other value throws `InvalidPlcConfiguration` naming the key and the expected kind, never the value. `null` and a blank string use the default; a blank `sandbox` in a profile falls back to the top-level setting, like an unset one.

| Value | 0.2.x | Now |
|---|---|---|
| `sandbox` `"false"`, `"off"`, `"no"` (for example from a database or JSON) | `true` | `false` |
| `sandbox` `"maybe"` | `true` | `InvalidPlcConfiguration` |
| `capabilities.cache.ttl` `"6h"` | `6` (seconds) | `InvalidPlcConfiguration` |
| A blank value, such as `PLC_TIMEOUT=` in `.env` or `''` from a database | the PHP cast: `0`, `false` or `''` | as if unset: the default (`soap.timeout` 60, `capabilities.cache.enabled` `true`); a profile's `sandbox` and `endpoints` fall back to the top-level setting; a top-level `sandbox` to `services.post-plc.sandbox`, then `false`; a top-level endpoint to Post's service address |

The new `soap.timeout` and `soap.connect_timeout` (see "New `soap` settings") follow the same rule: `"abc"`, `0` or a negative number throws instead of falling back to PHP's `default_socket_timeout`. Values that come through `env()` are rarely affected, because `env()` already turns `"true"` and `"false"` into booleans. Check profiles you load from a database or JSON.

### `identifier` no longer defaults to `app.name`

`identifier` is sent as `CustomerProduct` ("Kunden System Information", at most 15 characters, optional). It is now read from the profile, then `post-plc.identifier` (`PLC_IDENTIFIER`), then `services.post-plc.identifier`; when none is set, `CustomerProduct` is not sent. Before, it fell back to `config('app.name')`, which fails Post's validation when the name is longer than 15 characters.

- `LaravelPostPlc::getIdentifier()` and `PlcConfiguration::$identifier` are `?string`. Handle `null` where you read them.
- The first parameter of `new PlcConfiguration(...)` is `?string $identifier`; an empty or blank string is stored as `null`.
- If Post should keep receiving a `CustomerProduct`, set `PLC_IDENTIFIER` to a value of at most 15 characters, such as `Shop AT`.

### The services have `forProfile()`

`PostPlcShippingAdapter`, `AllowedServicesResolver`, `ReturnShipmentFactory` and `ReturnLabelService` have `forProfile(string|PlcConfiguration $profile)`, which returns a new instance for that profile. The container-resolved services always use the default account, so a row built for another profile and sent through `app(ReturnLabelService::class)` went to the default account's endpoint. Replace the manual construction:

```php
// Before
$client = app(LaravelPostPlc::class)->forProfile('store-b');
$adapter = new PostPlcShippingAdapter($client);
$returns = new ReturnLabelService($client, app(ShipmentValidator::class));
$row = (new ReturnShipmentFactory($client))->fromAddresses($customer, $warehouse);

// Now
$adapter = app(PostPlcShippingAdapter::class)->forProfile('store-b');
$returns = app(ReturnLabelService::class)->forProfile('store-b');
$row = $returns->factory()->fromAddresses($customer, $warehouse);
```

The manual construction keeps working. `ReturnLabelService::factory()` is new: it builds rows with the credentials of the profile the service sends to.

### `ricorocks-digital-agency/soap` was removed

The package calls `SoapClient` itself. If your application used the dependency only through this package, remove its references. Replace `Soap::fake()` in your tests with `LaravelPostPlc::fake()` or `FakePlcTransport`:

```php
// Before
Soap::fake(['*' => Response::new(['pdfData' => '...'])]);
Soap::assertSentCount(1);

// Now
use AlexanderPoellmann\LaravelPostPlc\Facades\LaravelPostPlc;

$fake = LaravelPostPlc::fake([
    'ImportShipmentResult' => ['ColloRow' => [
        ['ColloCodeList' => ['ColloCodeRow' => [['Code' => '1000000000000000000001', 'NumberTypeID' => 213]]]],
    ]],
    'pdfData' => '...',
]);
$fake->assertSentCount(1);
```

Give a faked shipment-creating call an answer with a tracking code, as above: the shipping adapter and `ReturnLabelService` treat an answer without one as a shipment that may exist and throw `PlcResponseException`. `fake()` without a response answers every call with `[]`.

A `SoapFault` no longer reaches your code: it becomes `PlcRequestException` with the fault code as `errorCode`, the fault string as `errorMessage` and the fault as `getPrevious()`. Replace `catch (SoapFault $e)` with `catch (PlcRequestException $e)`.

### `request()` and `getResponse()` return `PlcResponse`

`LaravelPostPlc::request()` returns `AlexanderPoellmann\LaravelPostPlc\Transport\PlcResponse` and `getResponse()` returns `?PlcResponse`, instead of the `Response` of `ricorocks-digital-agency/soap`.

| Before | Now |
|---|---|
| `$response->response` | `$response->result` |
| `$response->errorCode` (magic property) | `$response->toArray()['errorCode']` or `LaravelPostPlc::toArray()` |
| `$response->trace()` | `$response->requestXml`, `$response->responseXml` (with `PLC_TRACE=true`) |

`SoapClient` now uses `SOAP_SINGLE_ELEMENT_ARRAYS`: a list with one item is returned as a one-element array, not as the item itself. The package's DTOs, `AllowedServices` and the adapters read both shapes. If your code walks `request()->result` or `toArray()` by hand, expect a list wherever the schema allows several items.

`PlcResponse` also has `method`, `location` and `trackingCodes()`. `toArray()`, `toCollection()`, `toData()` and `toObject()` on the client keep their signatures. `toArray()`/`toCollection()` return the new list shapes (see above), and all four throw `PlcResponseException` for shipment-creating operations (see "`PlcResponseException` and `PlcRequestException::$response`").

### Custom transports: `PlcTransport::call()`

```php
// Before (Response of ricorocks-digital-agency/soap)
public function call(string $endpoint, ServiceMethods $method, array $payload): Response;

// Now
public function call(string $location, ServiceMethods $method, array $payload): AlexanderPoellmann\LaravelPostPlc\Transport\PlcResponse;
```

`$location` is the service address. Return `new PlcResponse($method, $location, $result)` and throw `PlcRequestException` when the call fails, with the `outcome` that describes the failure (see "`PlcRequestException` has an outcome"; `PlcRequestException::fromSoapFault()` defaults to `PlcCallOutcome::Unknown`). To change only how `SoapClient` is built, bind your own `AlexanderPoellmann\LaravelPostPlc\Contracts\SoapClientFactory` instead. Return the package's `AlexanderPoellmann\LaravelPostPlc\Transport\PlcSoapClient` (or a subclass) from it: with a plain `SoapClient`, every `SoapFault` is reported with the outcome `Unknown`.

`new LaravelPostPlc()` without a transport no longer creates a `SoapPlcTransport`: it resolves `PlcTransport` from the container for each call, so a transport you bind, and `LaravelPostPlc::fake()`, are used. The protected `$transport` then stays `null`, and `$response` is `?PlcResponse`: a subclass that calls `$this->transport->call()` must resolve `PlcTransport` itself.

### `ColloCode` is now `ColloCodeRow`

`AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ColloCode` was renamed to `ColloCodeRow`, the name of the type in Post's schema. There is no alias. Replace every `use …\ColloCode;` and `new ColloCode(...)`; the constructor is unchanged apart from `$Code`, which is now nullable.

### Products, services and printer languages follow Post's current mapping file

The enums follow Post's current `PLCMapping.xlsx` (published November 2026, still labelled 2.0 / 26.02.2025). Cases for codes that Post discontinued were removed. The codes themselves still pass through `ProductCode`, `FeatureCode` or a raw string, so a contract that still uses one keeps working:

| Removed | Code | Instead |
|---|---|---|
| `PostProductCodes::RetourpaketInternationalStandard` | `66` | `ProductCode::from('66')` or `'66'` |
| `Features::PreferredDate` (Wunschtermin) | `020` | `FeatureRow::make('020', …)` |
| `Features::ContractPersonalDelivery` (Vertragssendung persönlich) | `047` | `FeatureRow::make('047')` |
| `PrinterLanguages::PDFZPL2` | `PDFZPL2` | `PrinterLanguages::PDF` or `ZPL2` |

`PostPlcShippingAdapter` accepts PDF, ZPL2 and None.

Renamed: `PostProductCodes::Kleinpaket` (the legacy code `12`) is now `PostProductCodes::KleinpaketLegacy`. No case is named `Kleinpaket` any more; Post's current "Kleinpaket" is `Kleinpaket2000` (`96`), and "Kleinpaket Plus" is `Kleinpaket2000Plus` (`16`).

`Features::LimitedQuantityDangerousGoods` (`074`) no longer takes a UN number: Post's file gives it no value. `FeatureRow::limitedQuantityDangerousGoods()` takes no argument, and `ShipmentValidator` no longer requires a numeric `Value1`:

```php
// Before
FeatureRow::limitedQuantityDangerousGoods('1234');

// Now
FeatureRow::limitedQuantityDangerousGoods();
```

New cases: `Features::PostPay` (`201`), `DirectDelivery` (`204`), `SundayDelivery` (`205`), `AnonymizedLabel` (`206`), `CustomsClearancePddp` (`207`), `PickupStationRedirectionBlock` (`209`), and `PostProductCodes::PaketKompakt` (`17`). If you `match` over `Features` or `PostProductCodes` without a `default` arm, add them.

New properties, added as the last constructor parameters, so positional calls keep working: `FeatureRow::$Value5` (with a fifth value parameter on `FeatureRow::make()`) and `ShipmentDocumentEntry::$Reference3`.

### `ImportPickupOrder` was removed

`ServiceMethods::ImportPickupOrder` and `DataTransferObjects\Requests\ImportPickupOrderRequest` were removed. `ImportPickupOrder` is not an operation of the PLC service: SoapClient refused it before sending. Use `ServiceMethods::ImportPickupOrderBusiness` with `ImportPickupOrderBusinessRequest`, which takes the same arguments.

### Response DTO properties are nullable where the schema allows nil

The properties of the DTOs that are hydrated from Post's answers are nullable wherever the schema declares the element `nillable`. Post does send nil for some of them, for example `OUCarrierThirdPartyID` on every collo code. Code that passes these values to a `string` or `int` parameter needs a null check:

| DTO | Properties that are now nullable |
|---|---|
| `ColloCodeRow` | `Code` |
| `ErrorRow` | `Code`, `Reference`, `Message` |
| `CarrierServiceRow` | `ThirdPartyID`, `Name`, `OrderID` |
| `AdditionalInformationResult` | `ThirdPartyID`, `Name` |
| `PickupDateTimeWindowRow` | `TimeFrom`, `TimeTo` |
| `ColloArticleRow` | `ArticleName`, `CustomsOptionID` |

`ColloArticleRow` is also sent in requests. `ShipmentValidator` now reports a missing `ArticleName` or `CustomsOptionID` as `article.required`, so an article without them is still refused before it is sent.

`xs:decimal` properties (`ColloRow::$Weight`, `ColloArticleRow::$Quantity`, `$ValueOfGoodsPerUnit` and `$ConsumerUnitNetWeight`) are read with `PlcDecimalCast`. A value that is not an `xs:decimal` (for example `"1,2"` or `"1.2E3"`) fails hydration; for shipment-creating operations that is a `PlcResponseException`.

### Validator codes follow Post's error list

`ShipmentValidator` and `PickupOrderValidator` report only rules that Post's mapping file states, with Post's code (without the `SN#` prefix) where one exists. If you match on `ValidationError::$code` or `ValidationResult::has()`, update these codes:

| Rule | Code before | Code now |
|---|---|---|
| Customs: sender without phone or e-mail | `10075` | `10074` (Post: sender) |
| Customs: recipient without phone or e-mail | `10074` | `10075` (Post: recipient) |
| Product not returned by `GetAllowedServicesForCountry` | `10055` | `10056` |
| Cash on delivery (`006`, `022`): missing, non-numeric or non-positive amount | `10067` | `10038` |
| Value (`011`), insurance (`063`): missing, non-numeric or non-positive amount | `10067` | `feature.amount_required` |
| Missing or invalid three-letter currency (`006`, `011`, `022`; for insurance `063`, only an invalid one, as before) | `10068` | `feature.currency_required` |

Post's `10067` is a currency that is not possible for the product, service and destination, and `10068` an amount above a maximum; the package no longer reports either. `10055` is Post's code for a product, service and destination that cannot be combined.

New rejections, before anything is sent:

- `10038`: cash on delivery above EUR 25,000.00 (when `Value2` is `EUR`).
- `10039`: value shipment (`011`) above EUR 10,000.00 (when `Value2` is `EUR`).
- `feature.amount_precision`: an amount in EUR with more than two fraction digits, such as `"10.555"`, for cash on delivery (`006`, `022`) and value shipments (`011`). Other currencies are not checked.
- `10048`: Wunsch-Zeitfenster (`118`) without Wunsch-Tag (`143`).
- `10071`: Same Day (`64`) with Fresh (`116`) without the recipient's phone and e-mail.
- `10097`: a customs article value of `0` or less. Before, `0` was accepted.
- `10098`: Wertpaket Premium (`97`) with more than one parcel.
- `10099`: Wertpaket Premium (`97`) without the recipient's e-mail.
- PostPay (`201`): `Value1` to `Value5` are required (`feature.amount_required`, `feature.currency_required`, `feature.value_required`), and `Value5` must be a date `Y-m-d` (`feature.date_format`).
- Direkt Zustellung (`204`): `Value1`, the locker ID, is required (`feature.value_required`).
- `10008`: a `ColloCodeRow` in a request's `ColloCodeList` without `Code`.
- `10089`: a pickup order whose `PickupDateTimeWindow` has no `TimeFrom` or `TimeTo`. Each missing field is reported on its own path.
- `10089`: a pickup `PickupDateTimeWindow` `Date` that is not a PLC date. 0.2.x sent it unchecked.
- `shipment.shipping_window`: `ShippingDateTimeTo` earlier than `ShippingDateTimeFrom`.
- `10090`: an empty entry in a pickup order's `ShipmentNumberList`.
- `shipment.credentials_mismatch`: `ReturnLabelService::createLabel()` and `createQr()` throw `ShipmentValidationException` when the row's `ClientID`, `OrgUnitID` or `OrgUnitGuid` differ from the profile the service sends with (the GUID is compared without regard to case). Build return rows with the service's `factory()`, or with `forProfile()` on both.

Relaxed:

- `NumberOfPackages` of a pickup order has no upper limit any more. Post's file gives none; the package used to reject more than 5. It must still be a positive whole number (`10090`).
- Pickup `Reference1` and `Reference2` may have up to 100 characters, as Post's file states, instead of 45.

### `toObject()` covers every operation

`toObject()` used to throw `LogicException` for every operation except `ImportShipment*` and `CompleteGroupageShipment`. It now returns a DTO for all 14 operations, named after the XSD response: `ImportAddressResult`, `PerformEndOfDayResult`, `PerformEndOfDaySelectResult`, `CancelShipmentsResult`, `GetAllowedServicesForCountryResult`, `GetAvailableTimeWindowsForPickupOrderResult`, `ImportPickupOrderBusinessResult`, `CancelPickupOrderResult` and `BuildGroupageShipmentResult`. If you caught the `LogicException` to fall back to `toArray()`, you can use the DTO instead.

`toObject()` and `toData()` do not throw on `errorCode`. If you call `ImportShipmentReturnImage`, `ImportShipmentForce` or `CompleteGroupageShipment` and read the answer with `toObject()`, check `errorCode` yourself; `PlcRequestException::fromErrorResponse($response)` gives the package's classification (see the next section).

### `PlcRequestException::fromErrorResponse()` for your own error checks

`PlcRequestException::fromErrorResponse(PlcResponse $response)` is new. It builds the exception the adapter throws for an error answer: it reads `errorCode` and `errorMessage` from Post's answer, and its outcome is `Unknown` when the answer also carries tracking codes or shipment documents, otherwise `Rejected`. You can pass the error code and message yourself as the second and third argument; a `null` one is read from the answer. When no `errorCode` is given and the answer has none, it throws `InvalidArgumentException`.

```php
$response = $client->request(ServiceMethods::ImportShipmentForce, $row, asRow: true);

if (filled($client->toObject()->errorCode)) {
    throw PlcRequestException::fromErrorResponse($response);
}
```

### The WSDL is bundled

The package ships Post's WSDL and XSDs in `resources/wsdl/` and loads them from there, so nothing is downloaded from Post at runtime. To use another copy, set `PLC_WSDL` (`post-plc.soap.wsdl`) to a local path or an `https` URL, for example `https://plc.post.at/Post.Webservice/ShippingService.svc?wsdl`.

### New `soap` settings

If you published the configuration, add the new section (the defaults apply when it is missing):

```php
'soap' => [
    // null: the WSDL bundled with the package. Otherwise a local path or an https URL.
    'wsdl' => env('PLC_WSDL'),
    'connect_timeout' => env('PLC_CONNECT_TIMEOUT', 10),
    'timeout' => env('PLC_TIMEOUT', 60),
    'trace' => env('PLC_TRACE', false),
],
```

The values are not cast in the configuration file: the package parses them strictly (see "Configuration values are parsed strictly"). `timeout` is the longest wait for each read of Post's answer, not for the whole call, and also applies to loading a remote WSDL.

### Dependencies

The package requires `alexanderpoellmann/shipping-contracts` `^0.1` instead of `dev-main`, and installs with Composer's default stability. If your application required `shipping-contracts` as `dev-main`, or lowered `minimum-stability` only for this package, require `^0.1` and drop that setting. `ricorocks-digital-agency/soap` is no longer a dependency (see "`ricorocks-digital-agency/soap` was removed"); `ext-soap` is still required.
