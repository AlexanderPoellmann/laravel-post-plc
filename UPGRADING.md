# Upgrading

The package is pre-1.0, so a minor release can contain breaking changes. Each section lists what to change when moving between two versions, newest first.

## From 0.2.x to 0.3.0

### The endpoints are service addresses and use https

`post-plc.endpoints.production` and `post-plc.endpoints.sandbox` (`PLC_ENDPOINT`, `PLC_SANDBOX_ENDPOINT`, and `endpoints` in a profile) are now the PLC service addresses, sent as `SoapClient`'s `location`:

| | Before | Now |
|---|---|---|
| production | `https://plc.post.at/Post.Webservice/ShippingService.svc?wsdl` | `https://plc.post.at/Post.Webservice/ShippingService.svc/secure` |
| sandbox | `https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc?wsdl` | `https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc/secure` |

A value that still ends in `?wsdl` is not converted. It throws `InvalidPlcConfiguration` when the configuration loads, with a message that names the key and the expected address. The same applies to other WSDL or XSD addresses and to a value that is not a URL with a host. Check your `.env`, a published `config/post-plc.php` and every profile's `endpoints`. If you never set these values, there is nothing to do.

Every endpoint must use `https`; 0.2.x accepted `http` for any host. Plain `http` is accepted only for `localhost`, `127.0.0.1` and `[::1]`, and a `PLC_WSDL` URL follows the same rule. If a proxy in your network only speaks `http`, run it on the same host and point the endpoint at `localhost`. See [Endpoints, WSDL and timeouts](README.md#endpoints-wsdl-and-timeouts).

### `PlcRequestException` has an outcome

In 0.2.x, `PlcRequestException` did not say whether PLC carried out the request. It was thrown for error responses, and also after PLC had created the shipment. Its new `$outcome` (`Enums\PlcCallOutcome`) is `NotSent`, `Rejected` or `Unknown`; the README's [Errors and recovery](README.md#errors-and-recovery) says what each means and what to do.

If your code retries on every `PlcRequestException`, retry only when `isSafeToResend()` is `true`:

```php
// Before
} catch (PlcRequestException $exception) {
    $this->release(60);
}

// Now
} catch (PlcRequestException $exception) {
    if ($exception->mayHaveChangedState()) {
        // Look the request up in PLC before resending it.
    } elseif ($exception->isSafeToResend()) {
        // NotSent, or Unknown on a read-only operation.
        $this->release(60);
    }
    // Rejected: fix the cause first; the same request is rejected again.
}
```

The constructor keeps its first three arguments and has new optional ones after them. The last is `PlcCallOutcome $outcome = PlcCallOutcome::Unknown`, so an exception you construct yourself says that PLC may have carried out the request. Pass `outcome: PlcCallOutcome::Rejected` where the failure rules that out.

Other cases that change for the same reason:

- An empty response to an operation that creates no shipment throws `PlcRequestException` with the `errorCode` `PlcRequestException::EMPTY_RESPONSE` and the outcome `Unknown`. 0.2.x returned it as a response whose `result` was `null`, which looked like a success.
- A SOAP `Client` fault to an operation that is not read-only, such as `ImportPickupOrderBusiness`, `PerformEndOfDay` or `CancelShipments`, is `Unknown`, so it no longer invites a resend.
- An `errorCode` that comes with tracking codes or shipment documents is `Unknown`: the shipment may exist.

### `PlcResponseException` and `PlcRequestException::$response`

For a shipment-creating operation, a response that the package cannot read now throws `PlcResponseException`:

- `request()` and `call()` throw it when `SoapClient` cannot decode the response or the response is empty. 0.2.x let the `SoapFault` of an undecodable response through.
- `toObject()`, `toData()`, `toArray()`, `toCollection()`, `PostPlcShippingAdapter::createShipment()` and both `ReturnLabelService` methods throw it when the response cannot be turned into DTOs or labels.
- The adapter and `ReturnLabelService` throw it for a response without an `errorCode` and without a tracking code. 0.2.x returned a result without tracking numbers.
- Invalid base64 PDF data in the adapter throws it instead of `PlcRequestException` with the error code `invalid_label_data`.

The exception carries the complete response and every tracking code found. Do not simply retry on it; its message says whether the shipment exists (see [Errors and recovery](README.md#errors-and-recovery)). In your tests, a faked shipment-creating call needs a response with a tracking code (see [`ricorocks-digital-agency/soap` was removed](#ricorocks-digital-agencysoap-was-removed)).

`PlcRequestException` has a new optional `$response` (`?PlcResponse`). It is set when PLC responded with an `errorCode`, or with an empty body to an operation that creates no shipment.

`ReturnLabelService::createLabel()` and `createQr()` now throw `PlcRequestException` when the response contains an `errorCode`, as the adapter does. Before, they returned the DTO and left the check to the caller.

### Return option and return route are sent in the right fields

0.2.x sent the return option and the return route in each other's field; 0.3.0 sends each in the right one. `ReturnModeID` is the return route (Rücksendeweg, `ReturnPaths`), and `ReturnOptionID` is the return option (Rücksendeoption, `ReturnOptions`):

| Builder call | Sent before | Sent now |
|---|---|---|
| `returnMode(ReturnOptions::Instant)` | `ReturnModeID=1` (read by PLC as route "Land-See") | `ReturnOptionID=1` |
| `returnMode(ReturnOptions::AfterDays, 5)` | `ReturnModeID=2`, `ReturnDays=5` (read as route "Luftweg") | `ReturnOptionID=2`, `ReturnDays=5` |
| `returnPath(ReturnPaths::Air)` | `ReturnOptionID=2` (read as option "nach … Tagen") | `ReturnModeID=2` |
| `returnMode(ReturnOptions::Instant)->returnPath(ReturnPaths::Air)` | `ReturnModeID=1`, `ReturnOptionID=2` | `ReturnModeID=2`, `ReturnOptionID=1` |

- If you call `returnMode()` and `returnPath()` with what you mean, there is nothing to change.
- If you swapped the arguments to get the result you wanted, undo that.
- If you set `ReturnModeID` and `ReturnOptionID` yourself, in an array or with `ShipmentRow::from()`, they are sent as given: put the route in `ReturnModeID` and the option in `ReturnOptionID`.
- A `ShipmentRow` that 0.2.x built and you stored or queued keeps the swapped fields. Drain such queues or rebuild stored rows before deploying 0.3.0.

`ShipmentValidator` reports `shipment.return_days` when `ReturnOptionID` is `AfterDays` (`2`) and `ReturnDays` is missing or not positive. Before, it checked `ReturnModeID`.

### Tracking numbers of parcels with several codes

The adapter still returns one `TrackingNumber` per parcel. Its `value` is now the parcel number (`NumberTypeID` `213`), and the parcel's other tracking codes are in `TrackingNumber::$aliases`. Before, the value was the parcel's first code. This changes the value when PLC lists another code first: for product 45 to Germany, the partner's `122201` code comes first. Domestic parcels, which carry only a `213` code, are unchanged.

If you stored the partner's code as the tracking number, find it with `$trackingNumber->hasAlias($code)`. `TrackingNumber::$aliases` needs `alexanderpoellmann/shipping-contracts` `^0.1` (see [Dependencies](#dependencies)). The README defines [tracking codes and tracking numbers](README.md#tracking-codes-and-tracking-numbers).

### Dates are sent as `xs:dateTime` in Austrian local time

`ShippingDateTimeFrom`, `ShippingDateTimeTo`, `ShipmentDocumentEntry` `DocumentDate` and the pickup `PickupDateTimeWindow` `Date` are sent as `xs:dateTime` without an offset, such as `2025-01-31T13:00:00`, in `post-plc.timezone` (`PLC_TIMEZONE`, default `Europe/Vienna`). In 0.2.x:

- `shippingWindow()` formatted a `DateTimeInterface` as `2025-01-31 13:00:00`, which the PLC schema does not allow;
- a `DateTimeInterface` in an array payload was sent with an offset (`DATE_ATOM`);
- strings, including every `DocumentDate` and pickup `Date`, were sent as given.

If you converted dates to Vienna time yourself, you can pass them as they are. A string the package cannot read is sent unchanged and reported by the validators. The rules are in [Dates and time zone](README.md#dates-and-time-zone).

### The shipping adapter requires a reference

`PostPlcShippingAdapter::createShipment()` throws `ShipmentValidationException` before sending when `Shipment::$reference` is missing or blank (`shipment.reference_required`) or longer than 50 characters (`shipment.reference_length`). The reference is sent as `Number`, which you need to cancel the shipment or look it up in PLC. Pass a reference that is unique in your application:

```php
new Shipment(sender: $sender, recipient: $recipient, parcels: $parcels, reference: 'ORDER-42');
```

### Profiles no longer inherit credentials

Each profile in `post-plc.profiles` must set `client_id`, `org_unit_id` and `org_unit_guid`. Before, a missing key was taken from the top-level settings, so a profile without `org_unit_guid` sent the default account's GUID with its own client ID, which PLC rejects (`SN#10005`). Now such a profile throws `InvalidPlcConfiguration` when it is loaded:

```text
PLC profile [store-b] does not define org_unit_guid. A profile must define client_id, org_unit_id and org_unit_guid itself, all three non-empty: credentials are never taken from the top-level configuration.
```

Add the missing credentials to every profile. `identifier`, `sandbox` and `endpoints` still fall back to the top-level settings when a profile leaves them unset or blank. An unknown profile throws `InvalidPlcConfiguration`, a subclass of the `InvalidArgumentException` thrown before.

### Credential formats are validated

`client_id` and `org_unit_id` must be digits only, from 1 to 2147483647, `org_unit_guid` must be a GUID, and `identifier` may have at most 15 characters (see [Formats](README.md#formats)). A non-empty value with another format throws `InvalidPlcConfiguration` when the configuration is built. Before, `SoapClient` sent a non-numeric ID as `0`. Check `PLC_CLIENT_ID`, `PLC_ORG_UNIT_ID`, `PLC_ORG_UNIT_GUID` and every profile for spaces, quotes or placeholders.

An array or object where the package expects a string, number or boolean throws `InvalidPlcConfiguration` with the full key and the type it found. Before, it caused a PHP warning or error.

A profile name cannot contain a dot. `config()` reads the dot as a nested key, so such a profile was never found; now `fromConfig()` and `forProfile()` throw `InvalidPlcConfiguration`. Rename the profile, for example `store.b` to `store-b`.

`request()` and `call()` now throw `InvalidPlcConfiguration` before sending when `client_id`, `org_unit_id` or `org_unit_guid` is empty. Before, a call on an unconfigured install went to PLC, which responded with an error. The check is skipped under `LaravelPostPlc::fake()`.

### Configuration values are parsed strictly

Booleans and whole numbers in the configuration are no longer cast the way PHP casts them. `sandbox`, `soap.trace` and `capabilities.cache.enabled` must be true or false, and `soap.timeout`, `soap.connect_timeout` and `capabilities.cache.ttl` must be whole numbers; [Endpoints, WSDL and timeouts](README.md#endpoints-wsdl-and-timeouts) lists the accepted values. Any other value throws `InvalidPlcConfiguration`. A blank value counts as unset for every setting, as `null` does. Profile credentials are never inherited, so a blank one is missing.

| Value | 0.2.x | Now |
|---|---|---|
| `sandbox` `"false"`, `"off"`, `"no"` (for example from a database or JSON) | `true` | `false` |
| `sandbox` `"maybe"` | `true` | `InvalidPlcConfiguration` |
| `capabilities.cache.ttl` `"6h"` | `6` (seconds) | `InvalidPlcConfiguration` |
| A blank value, such as `PLC_TIMEOUT=` in `.env` or `''` from a database | the PHP cast: `0`, `false` or `''` | as if unset: the fallback or default, such as `services.post-plc.client-id` for `PLC_CLIENT_ID=` or `Europe/Vienna` for `PLC_TIMEZONE=`; a blank profile credential is missing |

Values that come through `env()` are rarely affected, because `env()` already turns `"true"` and `"false"` into booleans. Check profiles you load from a database or JSON.

### `identifier` no longer defaults to `app.name`

`identifier` is sent as `CustomerProduct`, at most 15 characters. It is read from the profile, then `post-plc.identifier` (`PLC_IDENTIFIER`), then `services.post-plc.identifier`. When none is set, `CustomerProduct` is not sent. Before, it fell back to `config('app.name')`, which PLC rejects when the name is longer than 15 characters.

- `LaravelPostPlc::getIdentifier()` and `PlcConfiguration::$identifier` are `?string`. Handle `null` where you read them.
- The first parameter of `new PlcConfiguration(...)` is `?string $identifier`; an empty or blank string is stored as `null`.
- To keep sending a `CustomerProduct`, set `PLC_IDENTIFIER` to at most 15 characters, such as `Shop AT`.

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

Give a faked shipment-creating call a response with a tracking code, as above. The shipping adapter and `ReturnLabelService` treat a response without one as a shipment that may exist and throw `PlcResponseException`. `fake()` without a response returns `[]` for every call.

A `SoapFault` no longer reaches your code: it becomes `PlcRequestException` with the fault code as `errorCode`, the fault string as `errorMessage` and the fault as `getPrevious()`. Replace `catch (SoapFault $e)` with `catch (PlcRequestException $e)`.

### `request()` and `getResponse()` return `PlcResponse`

`LaravelPostPlc::request()` returns `AlexanderPoellmann\LaravelPostPlc\Transport\PlcResponse`, and `getResponse()` returns `?PlcResponse`, instead of the `Response` of `ricorocks-digital-agency/soap`.

| Before | Now |
|---|---|
| `$response->response` | `$response->result` |
| `$response->errorCode` (magic property) | `$response->toArray()['errorCode']` or `LaravelPostPlc::toArray()` |
| `$response->trace()` | `$response->requestXml`, `$response->responseXml` (with `PLC_TRACE=true`) |

`SoapClient` now uses `SOAP_SINGLE_ELEMENT_ARRAYS`: a list with one item is a one-element array, not the item itself. The package's DTOs, `AllowedServices` and the adapters read both shapes. If your code walks `request()->result` or `toArray()` by hand, expect a list wherever the schema allows several items.

`PlcResponse` also has `method`, `location` and `trackingCodes()`. `toArray()`, `toCollection()`, `toData()` and `toObject()` on the client keep their signatures. `toArray()` and `toCollection()` return the new list shapes, and all four throw `PlcResponseException` for shipment-creating operations (see [`PlcResponseException` and `PlcRequestException::$response`](#plcresponseexception-and-plcrequestexceptionresponse)).

### Custom transports: `PlcTransport::call()`

```php
// Before (Response of ricorocks-digital-agency/soap)
public function call(string $endpoint, ServiceMethods $method, array $payload): Response;

// Now
public function call(string $location, ServiceMethods $method, array $payload): AlexanderPoellmann\LaravelPostPlc\Transport\PlcResponse;
```

`$location` is the service address. Return `new PlcResponse($method, $location, $result)`, and throw `PlcRequestException` when the call fails, with the `outcome` that describes the failure (see [`PlcRequestException` has an outcome](#plcrequestexception-has-an-outcome)). `PlcRequestException::fromSoapFault()` defaults to `PlcCallOutcome::Unknown`.

To change only how `SoapClient` is built, bind your own `Contracts\SoapClientFactory` instead. Return the package's `Transport\PlcSoapClient`, or a subclass, from it: with a plain `SoapClient`, every `SoapFault` has the outcome `Unknown`.

`new LaravelPostPlc()` without a transport no longer creates a `SoapPlcTransport`. It resolves `PlcTransport` from the container for each call, so a transport you bind, and `LaravelPostPlc::fake()`, are used. The protected `$transport` then stays `null`, and `$response` is `?PlcResponse`: a subclass that calls `$this->transport->call()` must resolve `PlcTransport` itself.

### `ColloCode` is now `ColloCodeRow`

`AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ColloCode` was renamed to `ColloCodeRow`, the name of the type in the PLC schema. There is no alias. Replace every `use …\ColloCode;` and `new ColloCode(...)`. The constructor is unchanged apart from `$Code`, which is now nullable.

### Products, services and printer languages follow the PLC mapping file

The enums follow the current PLC mapping file (`PLCMapping.xlsx`, published 2026-11, still labeled 2.0 / 2025-02-26). Cases for discontinued codes were removed. The codes still pass through `ProductCode`, `FeatureCode` or a raw string, so a contract that still uses one keeps working:

| Removed | Code | Instead |
|---|---|---|
| `PostProductCodes::RetourpaketInternationalStandard` | `66` | `ProductCode::from('66')` or `'66'` |
| `Features::PreferredDate` (Wunschtermin) | `020` | `FeatureRow::make('020', …)` |
| `Features::ContractPersonalDelivery` (Vertragssendung persönlich) | `047` | `FeatureRow::make('047')` |
| `PrinterLanguages::PDFZPL2` | `PDFZPL2` | `PrinterLanguages::PDF` or `ZPL2` |

`PostPlcShippingAdapter` accepts PDF, ZPL2 and None.

`PostProductCodes::Kleinpaket` (the legacy code `12`) is now `PostProductCodes::KleinpaketLegacy`. No case is named `Kleinpaket` any more: the current "Kleinpaket" is `Kleinpaket2000` (`96`), and "Kleinpaket Plus" is `Kleinpaket2000Plus` (`16`).

`Features::LimitedQuantityDangerousGoods` (`074`) no longer takes a UN number, because the mapping file gives it no value. `FeatureRow::limitedQuantityDangerousGoods()` takes no argument, and `ShipmentValidator` no longer requires a numeric `Value1`:

```php
// Before
FeatureRow::limitedQuantityDangerousGoods('1234');

// Now
FeatureRow::limitedQuantityDangerousGoods();
```

New cases: `Features::PostPay` (`201`), `DirectDelivery` (`204`), `SundayDelivery` (`205`), `AnonymizedLabel` (`206`), `CustomsClearancePddp` (`207`), `PickupStationRedirectionBlock` (`209`), and `PostProductCodes::PaketKompakt` (`17`). If you `match` over `Features` or `PostProductCodes` without a `default` arm, add them.

New properties, added as the last constructor parameters, so positional calls keep working: `FeatureRow::$Value5` (with a fifth value parameter on `FeatureRow::make()`) and `ShipmentDocumentEntry::$Reference3`.

### `ImportPickupOrder` was removed

`ServiceMethods::ImportPickupOrder` and `DataTransferObjects\Requests\ImportPickupOrderRequest` were removed. `ImportPickupOrder` is not a PLC operation, and `SoapClient` refused it before sending. Use `ServiceMethods::ImportPickupOrderBusiness` with `ImportPickupOrderBusinessRequest`, which takes the same arguments.

### Response DTO properties are nullable where the schema allows nil

The properties of the response DTOs are nullable wherever the schema declares the element `nillable`. PLC does send nil for some of them, for example `OUCarrierThirdPartyID` on every tracking code. Code that passes these values to a `string` or `int` parameter needs a null check:

| DTO | Properties that are now nullable |
|---|---|
| `ColloCodeRow` | `Code` |
| `ErrorRow` | `Code`, `Reference`, `Message` |
| `CarrierServiceRow` | `ThirdPartyID`, `Name`, `OrderID` |
| `AdditionalInformationResult` | `ThirdPartyID`, `Name` |
| `PickupDateTimeWindowRow` | `TimeFrom`, `TimeTo` |
| `ColloArticleRow` | `ArticleName`, `CustomsOptionID` |

`ColloArticleRow` is also sent in requests. `ShipmentValidator` reports a missing `ArticleName` or `CustomsOptionID` as `article.required`, so such an article is still rejected before it is sent.

`xs:decimal` properties (`ColloRow::$Weight`, `ColloArticleRow::$Quantity`, `$ValueOfGoodsPerUnit` and `$ConsumerUnitNetWeight`) are read with `PlcDecimalCast`. A value that is not an `xs:decimal`, such as `"1,2"` or `"1.2E3"`, fails hydration; for shipment-creating operations that is a `PlcResponseException`.

### Validator codes follow the PLC error list

`ShipmentValidator` and `PickupOrderValidator` report only rules that the PLC mapping file states, with the PLC code (without the `SN#` prefix) where one exists. If you match on `ValidationError::$code` or `ValidationResult::has()`, update these codes:

| Rule | Code before | Code now |
|---|---|---|
| Customs: sender without phone or email | `10075` | `10074` |
| Customs: recipient without phone or email | `10074` | `10075` |
| Product not returned by `GetAllowedServicesForCountry` | `10055` | `10056` |
| Cash on delivery (`006`, `022`): missing, non-numeric or non-positive amount | `10067` | `10038` |
| Value (`011`), insurance (`063`): missing, non-numeric or non-positive amount | `10067` | `feature.amount_required` |
| Missing or invalid three-letter currency (`006`, `011`, `022`; for insurance `063`, only an invalid one, as before) | `10068` | `feature.currency_required` |

In the PLC error list, `10067` is a currency that is not possible for the product, service and destination, `10068` an amount above a maximum, and `10055` a product, service and destination that cannot be combined. The package reports none of them.

New rejections, before anything is sent (the README's [code table](README.md#validate-before-sending) describes each rule):

- Amounts: `10038` and `10039` (EUR limits of cash on delivery and value shipments), `feature.amount_precision` (more than two fraction digits in EUR) and `10097` (a customs article value of `0`, accepted before).
- Services: `10048`, `10071`, `10098` and `10099`, and the values of PostPay (`201`) and Direkt Zustellung (`204`).
- Codes and dates: `10008` (a `ColloCodeRow` without `Code`), `shipment.shipping_window`, and for pickup orders `10089` (`TimeFrom`, `TimeTo` and a `Date` that is not a PLC date) and `10090` (an empty entry in `ShipmentNumberList`).
- `shipment.credentials_mismatch`: `ReturnLabelService::createLabel()` and `createQr()` throw `ShipmentValidationException` when the row's credentials differ from the profile the service sends with. Build return rows with the service's `factory()`, or call `forProfile()` on both.

Relaxed:

- `NumberOfPackages` of a pickup order has no upper limit any more; the package used to reject more than 5. It must still be a positive whole number (`10090`).
- Pickup `Reference1` and `Reference2` may have up to 100 characters instead of 45.

### `toObject()` covers every operation

`toObject()` used to throw `LogicException` for every operation except `ImportShipment*` and `CompleteGroupageShipment`. It now returns a DTO for all 14 operations, named after the XSD response: `ImportAddressResult`, `PerformEndOfDayResult`, `PerformEndOfDaySelectResult`, `CancelShipmentsResult`, `GetAllowedServicesForCountryResult`, `GetAvailableTimeWindowsForPickupOrderResult`, `ImportPickupOrderBusinessResult`, `CancelPickupOrderResult` and `BuildGroupageShipmentResult`. If you caught the `LogicException` to fall back to `toArray()`, you can use the DTO instead.

`toObject()` and `toData()` do not throw on `errorCode`. If you call `ImportShipmentReturnImage`, `ImportShipmentForce` or `CompleteGroupageShipment` and read the response with `toObject()`, check `errorCode` yourself.

### `PlcRequestException::fromErrorResponse()` for your own error checks

`PlcRequestException::fromErrorResponse(PlcResponse $response)` is new. It builds the exception the adapter throws for an error response, reading `errorCode` and `errorMessage` from the response. You can pass the error code and message yourself as the second and third argument; a `null` one is read from the response. When neither the arguments nor the response have an `errorCode`, it throws `InvalidArgumentException`.

```php
$response = $client->request(ServiceMethods::ImportShipmentForce, $row, asRow: true);

if (filled($client->toObject()->errorCode)) {
    throw PlcRequestException::fromErrorResponse($response);
}
```

### The WSDL is bundled

The package ships the PLC WSDL and XSDs in `resources/wsdl/` and loads them from there, so nothing is downloaded at runtime. To use another copy, set `PLC_WSDL` (`post-plc.soap.wsdl`) to a local path or an `https` URL, for example `https://plc.post.at/Post.Webservice/ShippingService.svc?wsdl`.

### New `soap` settings

If you published the configuration, add the new section (the defaults apply when it is missing):

```php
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

The configuration file does not cast these values; the package parses them strictly (see [Configuration values are parsed strictly](#configuration-values-are-parsed-strictly)).

### Dependencies

The package requires `alexanderpoellmann/shipping-contracts` `^0.1` instead of `dev-main` and installs with Composer's default stability. If your application required `shipping-contracts` as `dev-main`, or lowered `minimum-stability` only for this package, require `^0.1` and drop that setting. `ricorocks-digital-agency/soap` is no longer a dependency (see [`ricorocks-digital-agency/soap` was removed](#ricorocks-digital-agencysoap-was-removed)); `ext-soap` is still required.
