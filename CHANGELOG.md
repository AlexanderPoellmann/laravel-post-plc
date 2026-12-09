# Changelog

All notable changes to `laravel-post-plc` will be documented in this file.

## Unreleased

## 0.3.0 - 2026-12-09

Before you upgrade:

- Endpoints are service addresses and must use `https` ([UPGRADING](UPGRADING.md#the-endpoints-are-service-addresses-and-use-https)).
- Failed calls have an outcome; resend only on `NotSent`, or on `Rejected` after fixing the cause ([UPGRADING](UPGRADING.md#plcrequestexception-has-an-outcome)).
- Handle `PlcResponseException`: Post answered a shipment-creating call, but the answer could not be read ([UPGRADING](UPGRADING.md#plcresponseexception-and-plcrequestexceptionresponse)).
- Return option and return route are sent in the right fields; drain queued or stored 0.2.x rows ([UPGRADING](UPGRADING.md#return-option-and-return-route-are-sent-in-the-right-fields)).
- A parcel's tracking number is Post's own parcel number, other codes are aliases ([UPGRADING](UPGRADING.md#tracking-numbers-of-parcels-with-several-codes)).
- Dates are sent as `xs:dateTime` in Austrian local time ([UPGRADING](UPGRADING.md#dates-are-sent-as-xsdatetime-in-austrian-local-time)).
- Profiles define their own credentials, credential formats are validated, every call to Post checks them (not under `fake()`), and configuration values are parsed strictly ([profiles](UPGRADING.md#profiles-no-longer-inherit-credentials), [formats](UPGRADING.md#credential-formats-are-validated), [strict values](UPGRADING.md#configuration-values-are-parsed-strictly)).
- `ricorocks-digital-agency/soap` is gone and `shipping-contracts` is `^0.1` ([UPGRADING](UPGRADING.md#dependencies)).

### Breaking

- Call PLC through a native `SoapClient` transport instead of `ricorocks-digital-agency/soap`, which was removed. `request()` and `getResponse()` return the package's `PlcResponse`, and `PlcTransport::call(string $location, ServiceMethods $method, array $payload): PlcResponse` has a new signature. See `UPGRADING.md`.
- `post-plc.endpoints.*` are the PLC service addresses (`…/ShippingService.svc/secure`), sent as `SoapClient`'s `location`. An old `?wsdl` value throws `InvalidPlcConfiguration` when the configuration loads.
- `SoapClient` uses `SOAP_SINGLE_ELEMENT_ARRAYS` (a one-item list is a one-element array), a connection timeout (`PLC_CONNECT_TIMEOUT`, 10 s) and a read timeout (`PLC_TIMEOUT`, 60 s, the longest wait for each read of the answer, not for the whole call; it also applies to loading a remote WSDL), WSDL caching and optional tracing (`PLC_TRACE`). Both timeouts must be whole numbers of at least 1.
- A `SoapFault` becomes `PlcRequestException`, with the fault code as `errorCode`, the fault string as `errorMessage` and the fault as the previous exception.
- Add `PlcResponseException`. When Post has answered `ImportShipment*` or `CompleteGroupageShipment` but the answer cannot be read, `toObject()`, `toData()`, the shipping adapter (including invalid base64 PDF data, formerly `PlcRequestException`) and `ReturnLabelService` throw it with the complete response and every tracking code found, instead of losing them. An empty answer to these operations, and an answer without an `errorCode` in which the adapter or `ReturnLabelService` finds no tracking code, throw it as well instead of returning an empty result. An empty answer to any other operation throws `PlcRequestException` with `errorCode` `PlcRequestException::EMPTY_RESPONSE` (`'EmptyResponse'`), the outcome `Unknown` and the response with the raw answer, even without `PLC_TRACE`, instead of returning a response whose `result` is `null` (for a read-only operation, the message says that the request only reads from Post and can be sent again). The message of `PlcResponseException` says that the shipment exists only when the answer carries tracking codes and no `errorCode`; otherwise it says that the shipment may exist and must be looked up in PLC before it is sent again, and it names an `errorCode` to check before `pdfData` is used. `PlcRequestException` has an optional `$response`.
- `toArray()` and `toCollection()` throw `PlcResponseException` for shipment-creating operations, like `toData()`.
- `ReturnLabelService::createLabel()` and `createQr()` throw `PlcRequestException` (with the response) when Post answers with an `errorCode`.
- `PlcRequestException` has an `$outcome` (`Enums\PlcCallOutcome`: `NotSent`, `Rejected`, `Unknown`) and `mayHaveCreatedShipment()`, and no longer means that Post did not carry out the request. The transport classifies each `SoapFault` by when it was raised and what it says: before sending or while connecting (`NotSent`); HTTP 401, 403, 404, 405 or 415, a fault of WCF's dispatcher for a message that never reached the operation (`DeserializationFailed`, `ActionNotSupported` or `InvalidMessage` in the dispatcher namespace, matched by namespace URI and local name), or a SOAP `Client` fault to a read-only operation (`GetAllowedServicesForCountry`, `GetAvailableTimeWindowsForPickupOrder`; new `ServiceMethods::isReadOnly()`) (`Rejected`); a read timeout, a broken connection, HTTP 408, 429 or 5xx, a SOAP `Server` or `InternalServiceFault` fault, or a SOAP `Client` fault to any other operation, because WCF also gives that code to faults its operations throw, possibly after they stored data (`Unknown`). `Unknown` means that Post may have carried out the request, whatever the operation: a pickup may be booked, a day closed. See `UPGRADING.md`.
- When `SoapClient` cannot decode Post's answer to `ImportShipment*` or `CompleteGroupageShipment` (a value the schema does not allow, a truncated or non-SOAP body), the transport throws `PlcResponseException` with the raw answer in `$response->responseXml`, even without `PLC_TRACE`, and the tracking codes read from it. Its message says that the shipment may exist and must be looked up in PLC before it is sent again. `DefaultSoapClientFactory::make()` returns the new `Transport\PlcSoapClient`, which records how far a call got and keeps its copy of the raw answer only until the call is decoded.
- An `errorCode` that comes together with tracking codes or shipment documents makes the shipping adapter and `ReturnLabelService` throw `PlcRequestException` with the outcome `Unknown` and a message that the shipment may exist, instead of reporting a rejection.
- An endpoint that is not a URL with a host, and WSDL or XSD addresses such as `?wsdl=wsdl0` or `?xsd=xsd0`, throw `InvalidPlcConfiguration` when the configuration loads. A blank endpoint in the configuration counts as unset: a profile's falls back to the top level, a top-level one to Post's service address. `new PlcConfiguration(...)` still refuses an empty endpoint. Every endpoint (top level and profile) and a `PLC_WSDL` that is a URL must use `https`; plain `http` is accepted only for `localhost`, `127.0.0.1` and `[::1]`. Another `http` address throws `InvalidPlcConfiguration` naming the key, never the value.
- Rename `DataTransferObjects\ColloCode` to `ColloCodeRow`, the type name in Post's schema. No alias is kept.
- Response DTO properties are nullable wherever the schema declares the element `nillable`: `ColloCodeRow::$Code`, all three of `ErrorRow`, `CarrierServiceRow::$ThirdPartyID`, `$Name` and `$OrderID`, `AdditionalInformationResult::$ThirdPartyID` and `$Name`, `PickupDateTimeWindowRow::$TimeFrom` and `$TimeTo`, `ColloArticleRow::$ArticleName` and `$CustomsOptionID`.
- `PostPlcShippingAdapter` requires `Shipment::$reference`, because Post's answer carries no shipment number and cancelling needs the `Number`. A missing or blank reference (`shipment.reference_required`) or one longer than 50 characters (`shipment.reference_length`) throws `ShipmentValidationException` before anything is sent. Add `ShipmentValidator::validateReference()`.
- The adapter's tracking number per parcel is Post's own parcel number (`NumberTypeID` `213`), with every other code of the parcel in `TrackingNumber::$aliases`. Before, it was the first code, which for product 45 to Germany is the partner's `122201` code. Requires `alexanderpoellmann/shipping-contracts` with `TrackingNumber::$aliases`.
- A profile in `post-plc.profiles` must define `client_id`, `org_unit_id` and `org_unit_guid` itself, all three non-empty; credentials are no longer inherited from the top-level settings. A profile without one throws `InvalidPlcConfiguration` naming the profile and the missing keys. `identifier`, `sandbox` and `endpoints` still fall back to the top-level settings, also when the profile leaves them blank (`''`), and the top-level configuration to `services.post-plc.*`. An unknown profile throws `InvalidPlcConfiguration` instead of a plain `InvalidArgumentException`.
- `client_id` and `org_unit_id` must be digits only, 1 to 2147483647 (`xs:int`), `org_unit_guid` a GUID (`ser:guid`), and `identifier` at most 15 characters. A non-empty value with another format throws `InvalidPlcConfiguration` when the configuration is built, naming the key and the profile but not the value. Empty top-level credentials are still allowed (`isConfigured()` is `false`), but `request()` and `call()` throw `InvalidPlcConfiguration` before anything is sent. The check runs before every real call and is skipped under `LaravelPostPlc::fake()`, where nothing reaches Post.
- Configuration values are checked when they are read. An array or object in a value that the package reads as a string, number or boolean (a credential, `identifier`, `sandbox`, an endpoint, a `soap.*` or `capabilities.cache.*` value, or a code in `capabilities.policy` or `customs.eu_country_codes`) throws `InvalidPlcConfiguration` naming the key and the type, never the value, instead of a PHP warning or error. Booleans (`sandbox`, `soap.trace`, `capabilities.cache.enabled`) and whole numbers (`soap.timeout`, `soap.connect_timeout`, `capabilities.cache.ttl`) are parsed strictly instead of cast: `"false"`, `"off"` and `"no"` are `false`, and a value that is not a boolean or whole number, such as `"maybe"` or `"abc"`, throws `InvalidPlcConfiguration` naming the key and the expected kind, never the value; `null` and a blank string (`PLC_TIMEOUT=` in `.env`) use the default, while `"0"` and `"false"` are not blank. A blank top-level `sandbox` falls back to `services.post-plc.sandbox`, then `false`, as an unset one does. A whole number is an integer, a float without a fraction, or a string of digits with an optional sign and optional surrounding whitespace (`"60.0"` and `"060"` are refused). A `capabilities.cache.ttl` of `0` or less switches caching off, even when `capabilities.cache.enabled` is `true`. The published configuration no longer casts these values. A profile's `endpoints` must be an array, `capabilities.policy.preferred_products` must be keyed by country (a list threw a `TypeError`), and a `default_profile` that is neither `null`, `''` nor a string throws instead of being ignored.
- `identifier` no longer falls back to `config('app.name')`. It comes from the profile, `post-plc.identifier` or `services.post-plc.identifier`, otherwise it is `null` and `CustomerProduct` is not sent. `LaravelPostPlc::getIdentifier()` and `PlcConfiguration::$identifier` are `?string`.
- Remove `PostProductCodes::RetourpaketInternationalStandard` (`66` Retourpaket International Standard). Post's current mapping file no longer lists it; Post gives no date. The code still passes through `ProductCode`.
- Remove `Features::PreferredDate` (`020` Wunschtermin). Post's current mapping file no longer lists it; Post gives no date. The code still passes through `FeatureCode`.
- Remove `Features::ContractPersonalDelivery` (`047` Vertragssendung persönlich): still listed in the current mapping file, but discontinued as of 31.12.2020 (Post's changelog 1.5). The code still passes through `FeatureCode`.
- Remove `PrinterLanguages::PDFZPL2`. Post's current mapping file no longer lists it; Post gives no date. `PostPlcShippingAdapter` accepts PDF, ZPL2 and None.
- Rename `PostProductCodes::Kleinpaket` (legacy code `12`) to `KleinpaketLegacy`. No case is named `Kleinpaket`.
- `FeatureRow::limitedQuantityDangerousGoods()` takes no argument, and `ShipmentValidator` no longer requires a numeric `Value1` for `074` Gefahrgut - begrenzte Menge (LQ): Post's current mapping file gives it no value.
- Remove `ServiceMethods::ImportPickupOrder` and `ImportPickupOrderRequest`, which are not operations of the PLC service. Use `ImportPickupOrderBusiness`.
- Fix the return fields: `returnMode(ReturnOptions)` is sent as `ReturnOptionID` (Rücksendeoption) and `returnPath(ReturnPaths)` as `ReturnModeID` (Rücksendeweg). They were swapped, so Post read the option as the route and the route as the option. `ShipmentValidator` checks `ReturnDays` against `ReturnOptionID` `AfterDays`. See `UPGRADING.md`.
- `ShipmentValidator` reports a customs sender without phone or e-mail as `10074` and a customs recipient without them as `10075`, as Post's error list does. The two codes were swapped.
- A product that `GetAllowedServicesForCountry` does not return is reported as `10056` ("Versandprodukt … kann für das Zielland … nicht genutzt werden") instead of `10055`.
- A missing or invalid amount is reported as `feature.amount_required` (value `011`, insurance `063`, PostPay `201`) or `10038` (cash on delivery `006`, `022`), and a missing or invalid currency as `feature.currency_required`, instead of `10067` and `10068`, which Post uses for other rules. An amount must be a positive `xs:decimal` as written: an exponent (`1e3`) or surrounding spaces are invalid, because the amount is sent unchanged.
- `ShipmentValidator` rejects cash on delivery above EUR 25,000.00 (`10038`) and value shipments above EUR 10,000.00 (`10039`), for amounts in EUR.
- `ShipmentValidator` rejects an amount in EUR with more than two fraction digits, such as `"10.555"`, for cash on delivery (`006`, `022`) and value shipments (`011`) (`feature.amount_precision`). Amounts in other currencies are not checked.
- `ShipmentValidator` rejects a customs article value of `0` or less (`10097`); a missing value stays `10076`.
- `ShipmentValidator` rejects Wunsch-Zeitfenster (`118`) without Wunsch-Tag (`143`) (`10048`).
- `ShipmentValidator` rejects Same Day (`64`) with Fresh (`116`) without the recipient's phone and e-mail (`10071`).
- `ShipmentValidator` rejects Wertpaket Premium (`97`) with more than one parcel (`10098`) or without the recipient's e-mail (`10099`).
- `ShipmentValidator` requires PostPay's (`201`) amount, currency, merchant name, order number and order date (`Y-m-d`, `feature.date_format`), and Direkt Zustellung's (`204`) locker ID.
- `ShipmentValidator` reports a `ColloCodeRow` without `Code` in a request's `ColloCodeList` as `10008`.
- `PickupOrderValidator` reports a missing `TimeFrom` or `TimeTo` of `PickupDateTimeWindow` as `10089`, and an empty entry in `ShipmentNumberList` as `10090`.
- `PickupOrderValidator` rejects a pickup `Date` that is not a PLC date (`10089`); 0.2.x sent it unchecked.
- `ShipmentValidator` rejects `ShippingDateTimeTo` earlier than `ShippingDateTimeFrom` (`shipment.shipping_window`).
- `ShipmentValidator` rejects a `ShippingDateTimeFrom`, `ShippingDateTimeTo` or `DocumentDate` string that it cannot read as a date (`shipment.datetime_format`); 0.2.x sent it unchecked.
- `ReturnLabelService::createLabel()` and `createQr()` reject a row whose `ClientID`, `OrgUnitID` or `OrgUnitGuid` differ from the service's profile (`shipment.credentials_mismatch`) before sending. The message names the field, not the value.
- `new LaravelPostPlc()` without a transport resolves `PlcTransport` from the container for each call; the protected `$transport` stays `null` and `$response` is `?PlcResponse`.

### Added

- Post's WSDL and XSDs are bundled in `resources/wsdl/` and loaded locally; `PLC_WSDL` (`post-plc.soap.wsdl`) selects another copy. Surrounding whitespace is ignored, and a blank value uses the bundled WSDL.
- The bundled WSDL is cached in memory only (`WSDL_CACHE_MEMORY`), so workers do not read the previous package version's schema from the disk cache after an upgrade. A configured `PLC_WSDL` is still cached in memory and on disk.
- `LaravelPostPlc::fake()` and the public `Testing\FakePlcTransport` (`responding()`, `sequence()`, `using()`, `failing()`, `assertSent()`, `assertSentCount()`, `assertNothingSent()`) for application tests. `fake()` forgets the scoped client, `AllowedServicesResolver`, `ReturnShipmentFactory`, `ReturnLabelService` and `PostPlcShippingAdapter`. Without a response, the fake answers `[]`; a faked shipment-creating call needs an answer with a tracking code. A faked call needs no credentials: the credential check is skipped under `fake()`.
- `LaravelPostPlc::fake()` also reaches clients, adapters and services resolved before it, including `forProfile()` clients: clients built by the container resolve `PlcTransport` for each call. A transport passed to the constructor is not replaced.
- `DocumentDate` and the pickup `Date` accept `DateTimeInterface`.
- `ShipmentValidator` reports a missing `ArticleName` or `CustomsOptionID` of a `ColloArticleRow` as `article.required`, which the non-null types enforced before.
- `Casts\PlcDecimalCast` reads the `xs:decimal` values `SoapClient` returns as strings (`ColloRow::$Weight`, `ColloArticleRow::$Quantity`, `$ValueOfGoodsPerUnit`, `$ConsumerUnitNetWeight`) as numbers. A value that is not an `xs:decimal` fails hydration, which becomes `PlcResponseException` for shipment-creating operations. Requests are sent unchanged.
- `toObject()` returns a DTO for every PLC operation: new `ImportAddressResult`, `PerformEndOfDayResult`, `PerformEndOfDaySelectResult` (with `errorList` of `ErrorRow`), `CancelShipmentsResult`, `GetAllowedServicesForCountryResult`, `GetAvailableTimeWindowsForPickupOrderResult`, `ImportPickupOrderBusinessResult`, `CancelPickupOrderResult` and `BuildGroupageShipmentResult`.
- `forProfile(string|PlcConfiguration $profile)` on `PostPlcShippingAdapter`, `AllowedServicesResolver`, `ReturnShipmentFactory` and `ReturnLabelService`, returning a new instance that sends with the profile's credentials to its endpoint.
- `ReturnLabelService::factory()`, a `ReturnShipmentFactory` for the profile the service sends to, so that a return row and its endpoint come from the same profile.
- `Features::PostPay` (`201`, Value1–Value5: amount, currency, merchant name, order number, order date).
- `Features::DirectDelivery` (`204` Direkt Zustellung, Value1: locker ID).
- `Features::SundayDelivery` (`205` Sonntagszustellung).
- `Features::AnonymizedLabel` (`206` Anonymisiertes Label).
- `Features::CustomsClearancePddp` (`207` Verzollung PDDP im DL).
- `Features::PickupStationRedirectionBlock` (`209` Umleitungssperre Poststation).
- `PostProductCodes::PaketKompakt` (`17`), offered by PLC for Austria but not yet listed in Post's mapping file; domestic, like `10`.
- `FeatureRow::$Value5` (`AdditionalInformationRow.Value5`, PostPay's order date) and a fifth value parameter on `FeatureRow::make()`; `feature.value_too_long` covers it.
- `ShipmentDocumentEntry::$Reference3`.
- `PlcRequestException::isSafeToResend()` (the same request can be sent again as it is: `NotSent`, or `Unknown` on a read-only operation) and `mayHaveChangedState()` (look it up in PLC first: `Unknown` on an operation that is not read-only; `mayHaveCreatedShipment()` implies it). After `Rejected`, both are `false`: fix the cause, then send a corrected request. The message of an `Unknown` exception to a read-only operation says that the request only reads from Post and can be sent again, instead of asking to check PLC.
- `PlcRequestException::fromErrorResponse(PlcResponse $response, ?string $errorCode = null, ?string $errorMessage = null)` builds the exception for an `errorCode` answer, reading a code or message that is not given from the answer.
- Contract tests: requests and responses are checked through a real `SoapClient` against Post's schema (the bundled WSDL and XSDs), and an opt-in `live` test group compares the bundled WSDL and XSDs with the ones Post serves, to detect schema drift. A scheduled workflow runs it every Monday, and the test workflow also runs when the bundled schema or the test fixtures change.

### Changed

- Dates are converted to Austrian local time (configurable via `post-plc.timezone`) and sent without an offset; `DATE_ATOM` with an offset is no longer used.
- `PickupOrderValidator` no longer limits `NumberOfPackages` to 5; Post's file gives no upper limit. It must still be a positive whole number (`10090`).
- Pickup `Reference1` and `Reference2` may have up to 100 characters, as Post's file states, instead of 45.
- Require `alexanderpoellmann/shipping-contracts` `^0.1` instead of `dev-main`. The package installs with Composer's default stability; `minimum-stability: dev` and `prefer-stable` are removed.
- A profile name that contains a dot throws `InvalidPlcConfiguration`, because `config()` reads the dot as a nested key.
- `AllowedServicesResolver::forCountries()` throws `InvalidArgumentException` for a country that is not a string, instead of a `TypeError`.

### Fixed

- `FeatureRow::cashOnDelivery()`, `cashOnDeliveryInternational()`, `valueShipment()` and `additionalInsurance()` send a float amount rounded to cents with two fraction digits and a dot (`199.99` as `"199.99"`, `19.9` as `"19.90"`). They used PHP's float-to-string conversion, which depends on the `precision` setting: with `precision` at `17` or `-1`, `0.1 + 0.2` became `"0.30000000000000004"`. `NAN` and `INF` throw `InvalidArgumentException`. An int or a string is sent as written; `FeatureRow::make()` does not format amounts.
- Dates are sent as `xs:dateTime` (`2026-12-09T13:00:00`); previously `2026-12-09 13:00:00` violated the PLC schema.

### Docs

- Error answers carry an error label in `pdfData`; every rejected import leaves a codeless error record in PLC that `CancelShipments` cannot find (`SN#10020`); PLC does not enforce unique shipment numbers; `toObject()` and `toData()` do not throw on `errorCode`.
- Enum docblocks give Post's current names, such as "Kleinpaket" (`96`) and "Kleinpaket Plus" (`16`), and the value fields of each service. `Features::ReturnReceipt` (`009` Rückschein) stays: Post's changelog 1.7 calls it discontinued as of 01.10.2021, but the current mapping file and `GetAllowedServicesForCountry` still offer it.
- The README lists the Post codes the validators report, with Post's text, and says that `PerformEndOfDay` fails with `SN#10120` when no shipment has all its labels printed.
- The README says that the merchant policy (`capabilities.policy`, `ServicePolicy`) is advisory: neither the validator nor the shipping adapter applies it, the application calls it. It also says that the `SoapClient` keeps the last request and answer in memory until the next call, whatever `PLC_TRACE` says.
- The README states the requirements (PHP 8.4, the `soap` extension, Laravel 12 or 13) and that `SN#10100` (the delivery time windows of Wertpaket Premium and Zeitfensterzustellung) is not checked, because Post does not document which field carries the window or in what format.

## 0.2.0

- Fix: read tracking codes from `ColloCodeRow`, the item element of `ArrayOfColloCodeRow` in the PLC schema. Before this, every successful `ImportShipment*`/`CompleteGroupageShipment` response failed to hydrate after the shipment had been created.
- Fix: send the org unit GUID of `ShipmentRow` as `OrgUnitGuid`, the element name in the PLC schema (https://plc.post.at/Post.Webservice/ShippingService.svc?xsd=xsd0, complexType `ShipmentRow`). The 2.0 entry below wrongly listed `OrgUnitGUID` as an exact wire name: the schema has no `OrgUnitGUID`, and because SOAP element names are case-sensitive, `ImportShipment` failed with `SN#10005 "Ungültige KundenID"`. `ShipmentRow::from()` still accepts stored rows with the `OrgUnitGUID` key; if both keys are present, `OrgUnitGuid` wins.
- Add a scoped `PostPlcShippingAdapter` implementing the shared `Carrier` and `CreatesShipments` capabilities, discoverable through `shipping.adapters` without global interface bindings.
- Keep product and printer configuration native to PLC, validate before import, normalize tracking and PDF/ZPL results, and cover adapter failures, profiles and scope isolation with regression tests.
- Fix unknown product/feature hydration through Spatie Data and normalize wrapped SOAP response collections.
- Refresh cached capability results on fresh lookups and surface PLC discovery errors without caching them.
- Normalize merchant policy codes, honor available fallback products, and scope policy instances to requests/jobs.
- Supply PDF printer defaults and explicit parcel data for returns; support Business Paketmarke QR requests.
- Complete v2 printer formats and correct insurance and German poste-restante validation against the workbook.
- Expand regression coverage and enforce LF line endings for consistent Pint checks on Windows and Linux.
- Update protocol coverage to Austrian Post PLC API v2.0 (26 February 2025).
- Add `ImportShipmentReturnImage`, `ImportShipmentForce`, `ImportPickupOrderBusiness`, `BuildGroupageShipment`, and `CompleteGroupageShipment` support while retaining the old pickup method for compatibility.
- Add all 22 current PLC product codes and all 49 current additional-service codes; retain four legacy product codes for existing contracts.
- Add forward-compatible `ProductCode` and `FeatureCode` value objects so new server-advertised codes can be used before a package release adds an enum constant.
- Add v2.0 shipment/importer/address/document/groupage fields and exact wire-name mappings such as `OrgUnitGUID` and `SecurePickupLocationTypeID`.
- Add first-class return shipment and return-label helpers, including QR returns through `ImportShipmentAndGenerateBarcode`.
- Expand allowed-service discovery into a typed capability catalog with names, sorting, contract-product metadata, feature names and configurable caching.
- Add merchant service policy for enabled/disabled products/features and per-country preferred products.
- Add named PLC profiles for multi-store, multi-tenant and multiple-contract applications.
- Correct API v2.0 field-length validation for addresses, article names and collo codes.
- Fix the Dependabot auto-merge repository condition and stale issue-template repository links inherited from the package skeleton.
- Add Pest coverage for API v2.0 catalogs, serialization, capabilities, caching, profiles, merchant policy and return workflows.

> **Note, added with 0.3.0:** some entries in this section did not hold for the 0.2.0 release. The mappings were not all exact wire names: `OrgUnitGUID` is not an element of Post's schema (0.2.0 sends `OrgUnitGuid`, see the second entry), and `returnMode()` and `returnPath()` filled `ReturnModeID` and `ReturnOptionID` the wrong way round (fixed in 0.3.0). The "old pickup method" `ImportPickupOrder` is not an operation of the PLC service, so it could not be called successfully (removed in 0.3.0). The "current" codes included ones Post's mapping file no longer lists or that Post has discontinued: product `66`, additional services `020` and `047`, and printer language `PDFZPL2` (removed in 0.3.0).

## 2026-09-25

- Scope client response state to each Laravel request/job and clear stale responses after failed calls.
- Preserve nested collection payloads and list structure during request normalization.
- Share address validation between shipments and pickup orders; clear stale fields when reusing address builders.
- Reject malformed discovery country codes and honor explicitly empty allowed-service results.
- Restrict the CI PHP matrix to supported versions and install SOAP for static analysis.
- Add PLC-aware shipment validation and allowed-services resolution.
- Add transport abstraction and null-only request normalization.
- Fix Post Express Österreich product code serialization and PO Box feature helper.
- Align DTOs, customs articles, printer defaults and request models with the older PLC API description.
- Add publishable package configuration with legacy configuration fallback.
- Add Pest tests, architecture checks, Larastan, Pint and GitHub Actions.
