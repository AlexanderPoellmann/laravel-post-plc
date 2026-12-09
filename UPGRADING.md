# Upgrading

The package is pre-1.0, so a minor release can contain breaking changes. Each section lists what to change when moving between two versions. Newer sections come first.

## From 0.2.x to 0.3.0

### The endpoints are service addresses

`post-plc.endpoints.production` and `post-plc.endpoints.sandbox` (`PLC_ENDPOINT`, `PLC_SANDBOX_ENDPOINT`, and `endpoints` in a profile) are now the PLC **service addresses**. They are sent as `SoapClient`'s `location`:

| | Before | Now |
|---|---|---|
| production | `https://plc.post.at/Post.Webservice/ShippingService.svc?wsdl` | `https://plc.post.at/Post.Webservice/ShippingService.svc/secure` |
| sandbox | `https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc?wsdl` | `https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc/secure` |

A value that still ends in `?wsdl` is not converted. It throws `InvalidPlcConfiguration` when the configuration loads, with a message that names the value and the expected form. So do an empty value, a value that is not an `http` or `https` URL with a host, and other WSDL or XSD addresses such as `?singleWsdl`, `?wsdl=wsdl0` or `?xsd=xsd0`. Check your `.env`, a published `config/post-plc.php` and every profile's `endpoints`. If you never set these values, there is nothing to do.

### The WSDL is bundled

The package ships Post's WSDL and XSDs in `resources/wsdl/` and loads them from there, so nothing is downloaded from Post at runtime. To use another copy, set `PLC_WSDL` (`post-plc.soap.wsdl`) to a local path or URL, for example `https://plc.post.at/Post.Webservice/ShippingService.svc?wsdl`.

### New `soap` settings

If you published the configuration, add the new section (the defaults apply when it is missing):

```php
'soap' => [
    // null: the WSDL bundled with the package. Otherwise a local path or URL.
    'wsdl' => env('PLC_WSDL'),
    'connect_timeout' => (int) env('PLC_CONNECT_TIMEOUT', 10),
    'timeout' => (int) env('PLC_TIMEOUT', 60),
    'trace' => (bool) env('PLC_TRACE', false),
],
```

`SoapClient` now uses `SOAP_SINGLE_ELEMENT_ARRAYS`: a list with one item is returned as a one-element array, not as the item itself. The package's DTOs, `AllowedServices` and the adapters read both shapes. If your code walks `request()->result` or `toArray()` by hand, expect a list wherever the schema allows several items.

### `request()` and `getResponse()` return `PlcResponse`

`LaravelPostPlc::request()` returns `AlexanderPoellmann\LaravelPostPlc\Transport\PlcResponse` and `getResponse()` returns `?PlcResponse`, instead of the `Response` of `ricorocks-digital-agency/soap`.

| Before | Now |
|---|---|
| `$response->response` | `$response->result` |
| `$response->errorCode` (magic property) | `$response->toArray()['errorCode']` or `LaravelPostPlc::toArray()` |
| `$response->trace()` | `$response->requestXml`, `$response->responseXml` (with `PLC_TRACE=true`) |

`PlcResponse` also has `method`, `location` and `trackingCodes()`. `toArray()`, `toCollection()`, `toData()` and `toObject()` on the client keep their signatures. `toArray()`/`toCollection()` return the new list shapes (see above), and `toData()`/`toObject()` throw `PlcResponseException` for shipment-creating operations (see below).

### `ricorocks-digital-agency/soap` was removed

The package calls `SoapClient` itself. If your application used the dependency only through this package, remove its references. Replace `Soap::fake()` in your tests with `LaravelPostPlc::fake()` or `FakePlcTransport`:

```php
// Before
Soap::fake(['*' => Response::new(['pdfData' => '...'])]);
Soap::assertSentCount(1);

// Now
use AlexanderPoellmann\LaravelPostPlc\Facades\LaravelPostPlc;

$fake = LaravelPostPlc::fake(['pdfData' => '...']);
$fake->assertSentCount(1);
```

A `SoapFault` no longer reaches your code: it becomes `PlcRequestException` with the fault code as `errorCode`, the fault string as `errorMessage` and the fault as `getPrevious()`. Replace `catch (SoapFault $e)` with `catch (PlcRequestException $e)`.

### Custom transports: `PlcTransport::call()`

```php
// Before (Response of ricorocks-digital-agency/soap)
public function call(string $endpoint, ServiceMethods $method, array $payload): Response;

// Now
public function call(string $location, ServiceMethods $method, array $payload): AlexanderPoellmann\LaravelPostPlc\Transport\PlcResponse;
```

`$location` is the service address. Return `new PlcResponse($method, $location, $result)` and throw `PlcRequestException` when the call fails, with the `outcome` that describes the failure (see below; `PlcRequestException::fromSoapFault()` defaults to `PlcCallOutcome::Unknown`). To change only how `SoapClient` is built, bind your own `AlexanderPoellmann\LaravelPostPlc\Contracts\SoapClientFactory` instead. Return the package's `AlexanderPoellmann\LaravelPostPlc\Transport\PlcSoapClient` (or a subclass) from it: with a plain `SoapClient`, every `SoapFault` is reported with the outcome `Unknown`.

The test helper `FakePlcTransport` moved from the package's tests to `AlexanderPoellmann\LaravelPostPlc\Testing\FakePlcTransport`. Its calls are recorded under `location` instead of `endpoint`.

### `PlcResponseException` and `PlcRequestException::$response`

Once Post has answered `ImportShipment`, `ImportShipmentAndGenerateBarcode`, `ImportShipmentReturnImage`, `ImportShipmentForce` or `CompleteGroupageShipment` with an answer `SoapClient` can decode, the shipment exists. If the answer cannot be turned into DTOs or labels, `toObject()`, `toData()`, `PostPlcShippingAdapter::createShipment()` and both `ReturnLabelService` methods now throw `PlcResponseException`. It carries the complete response and every tracking code found. Do not retry on it: recover the label from `$exception->response` (see "Errors and recovery" in the README). When `SoapClient` could not decode the answer at all (`$exception->response->result` is `null`), the shipment may exist: its message says so, and you should look the shipment up in PLC before sending it again.

Invalid base64 PDF data in the adapter used to throw `PlcRequestException` with the error code `invalid_label_data`; it now throws `PlcResponseException`, because the shipment already exists.

`PlcRequestException` has a new optional `$response` (`?PlcResponse`). It is set when Post answered with an `errorCode`. The constructor's existing three arguments are unchanged.

`ReturnLabelService::createLabel()` and `createQr()` now throw `PlcRequestException` when the response contains an `errorCode`, as the adapter does. Before, they returned the DTO and left the check to the caller.

### `PlcRequestException` has an outcome

`PlcRequestException` no longer means that Post did not carry out the request. Its new `$outcome` (`AlexanderPoellmann\LaravelPostPlc\Enums\PlcCallOutcome`) says what happened:

| Outcome | Meaning | What to do |
|---|---|---|
| `NotSent` | Post never received a complete request (WSDL not loadable, refused before sending, no connection). | Send it again. |
| `Rejected` | Post answered and did not carry it out (an `errorCode` without tracking codes or shipment documents, a SOAP `Client` fault, a WCF dispatcher fault for a message that never reached the operation, HTTP 401, 403, 404, 405 or 415). | Fix the cause, then send it again. |
| `Unknown` | Post may have carried it out (a timeout or broken connection after sending, HTTP 408, 429 or 5xx, a SOAP `Server` fault, an `errorCode` that comes with tracking codes or shipment documents). | Look it up in PLC before sending it again. |

`$exception->mayHaveCreatedShipment()` is `true` for `Unknown` on the five shipment-creating operations. If your code retries on every `PlcRequestException`, retry only on `NotSent`, and on `Rejected` after fixing the cause:

```php
// Before
} catch (PlcRequestException $exception) {
    $this->release(60);
}

// Now
} catch (PlcRequestException $exception) {
    if ($exception->mayHaveCreatedShipment()) {
        // Look the shipment up in PLC before sending it again.
    } elseif ($exception->outcome === PlcCallOutcome::NotSent) {
        $this->release(60);
    }
}
```

The constructor has a new last parameter, `PlcCallOutcome $outcome = PlcCallOutcome::Rejected`, so existing calls with an `errorCode` keep their meaning. `PlcRequestException::fromSoapFault()` has a new last parameter `$outcome`, which defaults to `Unknown`.

Further changes in the same direction:

- When the shipping adapter or `ReturnLabelService` receives an `errorCode` together with tracking codes or shipment documents, the `PlcRequestException` has the outcome `Unknown` and says that the shipment may exist.
- When `SoapClient` cannot decode Post's answer to a shipment-creating operation (a value the schema does not allow, a truncated or non-SOAP body), `request()` and `call()` throw `PlcResponseException` instead of `PlcRequestException`. `$exception->response->result` is then `null` and `$exception->response->responseXml` holds the raw answer, even without `PLC_TRACE`. `toArray()` and `toCollection()` are guarded like `toData()`.
- With `PLC_TRACE=true`, a fault raised before sending no longer carries the XML of the previous call: `requestXml` and `responseXml` are `null`.

### `ColloCode` is now `ColloCodeRow`

`AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ColloCode` was renamed to `ColloCodeRow`, the name of the type in Post's schema. There is no alias. Replace every `use …\ColloCode;` and `new ColloCode(...)`; the constructor is unchanged apart from `$Code`, which is now nullable.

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

### `toObject()` covers every operation

`toObject()` used to throw `LogicException` for every operation except `ImportShipment*` and `CompleteGroupageShipment`. It now returns a DTO for all 14 operations, named after the XSD response: `ImportAddressResult`, `PerformEndOfDayResult`, `PerformEndOfDaySelectResult`, `CancelShipmentsResult`, `GetAllowedServicesForCountryResult`, `GetAvailableTimeWindowsForPickupOrderResult`, `ImportPickupOrderBusinessResult`, `CancelPickupOrderResult` and `BuildGroupageShipmentResult`. If you caught the `LogicException` to fall back to `toArray()`, you can use the DTO instead.

`toObject()` and `toData()` do not throw on `errorCode`. If you call `ImportShipmentReturnImage`, `ImportShipmentForce` or `CompleteGroupageShipment` and read the answer with `toObject()`, check `errorCode` yourself; `PlcRequestException::fromErrorAnswer($response, $errorCode, $errorMessage)` gives the package's classification.

### The shipping adapter requires a reference

`PostPlcShippingAdapter::createShipment()` throws `ShipmentValidationException` before sending when `Shipment::$reference` is missing or blank (`shipment.reference_required`) or longer than 50 characters (`shipment.reference_length`). Post's answer carries no shipment number, so the reference, sent as `Number`, is the only way to cancel the shipment or look it up in PLC. Pass a reference that is unique in your application:

```php
new Shipment(sender: $sender, recipient: $recipient, parcels: $parcels, reference: 'ORDER-42');
```

### Tracking numbers of parcels with several codes

The adapter still returns one `TrackingNumber` per parcel. Its `value` is now Post's own parcel number (`NumberTypeID` `213`) and the parcel's other codes are in `TrackingNumber::$aliases`. Before, the value was the first code of the parcel. This changes the value when Post lists another code first: for product 45 to Germany, Post sends the partner's `122201` code before its `213` code, so the value used to be the partner's code and is now Post's number, with the partner's code as an alias. Domestic parcels, which carry only a `213` code, are unchanged. If you stored the partner's code as the tracking number, look it up in `aliases` (`$trackingNumber->hasAlias($code)`). This needs `alexanderpoellmann/shipping-contracts` with `TrackingNumber::$aliases`.

### WCF dispatcher faults are `Rejected`

A SOAP fault whose `faultcode` is `DeserializationFailed`, `ActionNotSupported` or `InvalidMessage` in the namespace `http://schemas.microsoft.com/net/2005/12/windowscommunicationfoundation/dispatcher` used to be `PlcCallOutcome::Unknown`. Post's dispatcher raises these before the operation runs, so nothing was created: `PlcRequestException::$outcome` is now `Rejected` and `mayHaveCreatedShipment()` is `false`. The code is matched by namespace and local name, whatever its prefix. `InternalServiceFault` in the same namespace and SOAP `Server` faults stay `Unknown`.

### Profiles no longer inherit credentials

A profile in `post-plc.profiles` must define `client_id`, `org_unit_id` and `org_unit_guid` itself, all three non-empty. Before, a missing key was taken from the top-level settings, so a profile without `org_unit_guid` silently sent the default account's GUID with its own client ID, which Post rejects (`SN#10005`). Now such a profile throws `InvalidPlcConfiguration` when it is loaded:

```text
PLC profile [store-b] does not define org_unit_guid. A profile must define client_id, org_unit_id and org_unit_guid itself, all three non-empty: credentials are never taken from the top-level configuration.
```

Add the missing credentials to every profile. `identifier`, `sandbox` and `endpoints` still fall back to the top-level settings, and the top-level configuration still falls back to `services.post-plc.*`. An unknown profile throws `InvalidPlcConfiguration` (a subclass of the `InvalidArgumentException` thrown before).

### Credential formats are validated

`client_id` and `org_unit_id` must be digits only, from 1 to 2147483647 (`xs:int` in Post's schema), `org_unit_guid` a GUID (`ser:guid`, either case), and `identifier` at most 15 characters. A non-empty value with another format throws `InvalidPlcConfiguration` when the configuration is built, by `fromConfig()` or `new PlcConfiguration(...)`; the message names the key and the profile, not the value. Before, `SoapClient` sent a non-numeric ID as `0`. Empty top-level credentials are still allowed, and `isConfigured()` reports them. Check your `.env` for spaces, quotes or placeholders in `PLC_CLIENT_ID`, `PLC_ORG_UNIT_ID` and `PLC_ORG_UNIT_GUID`, and in every profile.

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

New cases: `Features::PostPay` (`201`), `DirectDelivery` (`204`), `SundayDelivery` (`205`), `AnonymisedLabel` (`206`), `CustomsClearancePddp` (`207`), `PickupStationRedirectionBlock` (`209`), and `PostProductCodes::PaketKompakt` (`17`). If you `match` over `Features` or `PostProductCodes` without a `default` arm, add them.

New properties, added as the last constructor parameters, so positional calls keep working: `FeatureRow::$Value5` (with a fifth value parameter on `FeatureRow::make()`) and `ShipmentDocumentEntry::$Reference3`.

### `ImportPickupOrder` was removed

`ServiceMethods::ImportPickupOrder` and `DataTransferObjects\Requests\ImportPickupOrderRequest` were removed. `ImportPickupOrder` is not an operation of the PLC service: SoapClient refused it before sending. Use `ServiceMethods::ImportPickupOrderBusiness` with `ImportPickupOrderBusinessRequest`, which takes the same arguments.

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

### Validator codes follow Post's error list

`ShipmentValidator` and `PickupOrderValidator` report only rules that Post's mapping file states, with Post's code (without the `SN#` prefix) where one exists. If you match on `ValidationError::$code` or `ValidationResult::has()`, update these codes:

| Rule | Code before | Code now |
|---|---|---|
| Customs: sender without phone or e-mail | `10075` | `10074` (Post: sender) |
| Customs: recipient without phone or e-mail | `10074` | `10075` (Post: recipient) |
| Product not returned by `GetAllowedServicesForCountry` | `10055` | `10056` |
| Cash on delivery (`006`, `022`): missing, non-numeric or non-positive amount | `10067` | `10038` |
| Value (`011`), insurance (`063`), PostPay (`201`): missing, non-numeric or non-positive amount | `10067` | `feature.amount_required` |
| Missing or invalid three-letter currency (`006`, `011`, `022`, `063`, `201`) | `10068` | `feature.currency_required` |
| Pickup `PickupDateTimeWindow.Date` not in the PLC date format | `pickup.datetime_format` | `10089` |

Post's `10067` is a currency that is not possible for the product, service and destination, and `10068` an amount above a maximum; the package no longer reports either. `10055` is Post's code for a product, service and destination that cannot be combined.

New rejections, before anything is sent:

- `10038`: cash on delivery above EUR 25,000.00 (when `Value2` is `EUR`).
- `10039`: value shipment (`011`) above EUR 10,000.00 (when `Value2` is `EUR`).
- `10048`: Wunsch-Zeitfenster (`118`) without Wunsch-Tag (`143`).
- `10071`: Same Day (`64`) with Fresh (`116`) without the recipient's phone and e-mail.
- `10097`: a customs article value of `0` or less. Before, `0` was accepted.
- `10098`: Wertpaket Premium (`97`) with more than one parcel.
- `10099`: Wertpaket Premium (`97`) without the recipient's e-mail.
- PostPay (`201`): `Value1` to `Value5` are required (`feature.amount_required`, `feature.currency_required`, `feature.value_required`), and `Value5` must be a date `Y-m-d` (`feature.date_format`).
- Direkt Zustellung (`204`): `Value1`, the locker ID, is required (`feature.value_required`).
- `10008`: a `ColloCodeRow` in a request's `ColloCodeList` without `Code`.
- `10089`: a pickup order whose `PickupDateTimeWindow` has no `TimeFrom` or `TimeTo`. Each missing field is reported on its own path.
- `10090`: an empty entry in a pickup order's `ShipmentNumberList`.
- `shipment.credentials_mismatch`: `ReturnLabelService::createLabel()` and `createQr()` throw `ShipmentValidationException` when the row's `ClientID`, `OrgUnitID` or `OrgUnitGuid` differ from the profile the service sends with (the GUID is compared without regard to case). Build return rows with the service's `factory()`, or with `forProfile()` on both.

Relaxed:

- `NumberOfPackages` of a pickup order has no upper limit any more. Post's file gives none; the package used to reject more than 5. It must still be a positive whole number (`10090`).
- Pickup `Reference1` and `Reference2` may have up to 100 characters, as Post's file states, instead of 45.

### `PlcRequestException::fromErrorAnswer()` takes the response alone

`PlcRequestException::fromErrorAnswer(PlcResponse $response)` reads `errorCode` and `errorMessage` from Post's answer. The three-argument form keeps working; a `null` second or third argument is read from the answer as well. When no `errorCode` is given and the answer has none, it throws `InvalidArgumentException`.

```php
// Before
throw PlcRequestException::fromErrorAnswer($response, $result->errorCode, $result->errorMessage);

// Now
throw PlcRequestException::fromErrorAnswer($response);
```
