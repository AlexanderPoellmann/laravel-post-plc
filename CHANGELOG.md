# Changelog

All notable changes to `laravel-post-plc` will be documented in this file.

## Unreleased

- **Breaking:** call PLC through a native `SoapClient` transport instead of `ricorocks-digital-agency/soap`, which was removed. `request()` and `getResponse()` return the package's `PlcResponse`, and `PlcTransport::call(string $location, ServiceMethods $method, array $payload): PlcResponse` has a new signature. See `UPGRADING.md`.
- **Breaking:** `post-plc.endpoints.*` are the PLC service addresses (`…/ShippingService.svc/secure`), sent as `SoapClient`'s `location`. An old `?wsdl` value throws `InvalidPlcConfiguration` when the configuration loads.
- Add: Post's WSDL and XSDs are bundled in `resources/wsdl/` and loaded locally; `PLC_WSDL` (`post-plc.soap.wsdl`) selects another copy.
- **Breaking:** `SoapClient` uses `SOAP_SINGLE_ELEMENT_ARRAYS` (a one-item list is a one-element array), a connection timeout (`PLC_CONNECT_TIMEOUT`, 10 s) and a response timeout (`PLC_TIMEOUT`, 60 s), WSDL caching and optional tracing (`PLC_TRACE`).
- **Breaking:** a `SoapFault` becomes `PlcRequestException`, with the fault code as `errorCode`, the fault string as `errorMessage` and the fault as the previous exception.
- **Breaking:** add `PlcResponseException`. When Post has accepted `ImportShipment*` or `CompleteGroupageShipment` but the answer cannot be read, `toObject()`, `toData()`, the shipping adapter (including invalid base64 PDF data, formerly `PlcRequestException`) and `ReturnLabelService` throw it with the complete response and every tracking code found, instead of losing them. `PlcRequestException` has an optional `$response`.
- **Breaking:** `ReturnLabelService::createLabel()` and `createQr()` throw `PlcRequestException` (with the response) when Post answers with an `errorCode`.
- Add: `LaravelPostPlc::fake()` and the public `Testing\FakePlcTransport` (`responding()`, `sequence()`, `using()`, `failing()`, `assertSent()`, `assertSentCount()`, `assertNothingSent()`) for application tests.
- **Breaking:** `PlcRequestException` has an `$outcome` (`Enums\PlcCallOutcome`: `NotSent`, `Rejected`, `Unknown`) and `mayHaveCreatedShipment()`, and no longer means that Post did not carry out the request. The transport classifies each `SoapFault` by when it was raised: before sending or while connecting (`NotSent`); a SOAP `Client` fault or HTTP 401, 403, 404, 405 or 415 (`Rejected`); a read timeout, a broken connection, HTTP 408, 429 or 5xx, or a SOAP `Server` fault (`Unknown`). See `UPGRADING.md`.
- **Breaking:** when `SoapClient` cannot decode Post's answer to `ImportShipment*` or `CompleteGroupageShipment` (a value the schema does not allow, a truncated or non-SOAP body), the transport throws `PlcResponseException` with the raw answer in `$response->responseXml`, even without `PLC_TRACE`, and the tracking codes read from it, instead of a `PlcRequestException` without the answer. `DefaultSoapClientFactory::make()` returns the new `Transport\PlcSoapClient`, which records how far a call got.
- **Breaking:** an `errorCode` that comes together with tracking codes or shipment documents makes the shipping adapter and `ReturnLabelService` throw `PlcRequestException` with the outcome `Unknown` and a message that the shipment may exist, instead of reporting a rejection.
- Fix: `LaravelPostPlc::fake()` also reaches clients, adapters and services resolved before it, including `forProfile()` clients: clients built by the container resolve `PlcTransport` for each call. A transport passed to the constructor is not replaced.
- Fix: the bundled WSDL is cached in memory only (`WSDL_CACHE_MEMORY`), so workers do not read the previous package version's schema from the disk cache after an upgrade. A configured `PLC_WSDL` is still cached in memory and on disk.
- **Breaking:** an empty endpoint, an endpoint that is not an `http` or `https` URL with a host, and WSDL or XSD addresses such as `?wsdl=wsdl0` or `?xsd=xsd0` throw `InvalidPlcConfiguration` when the configuration loads.

- Fix: dates are sent as `xs:dateTime` (`2026-12-09T13:00:00`); previously `2026-12-09 13:00:00` violated the PLC schema.
- Change: dates are converted to Austrian local time (configurable via `post-plc.timezone`) and sent without an offset; `DATE_ATOM` with an offset is no longer used.
- Add: `DocumentDate` and the pickup `Date` accept `DateTimeInterface`; invalid date strings are reported by the validators.

- **Breaking:** rename `DataTransferObjects\ColloCode` to `ColloCodeRow`, the type name in Post's schema. No alias is kept.
- **Breaking:** response DTO properties are nullable wherever the schema declares the element `nillable`: `ColloCodeRow::$Code`, all three of `ErrorRow`, `CarrierServiceRow::$ThirdPartyID`, `$Name` and `$OrderID`, `AdditionalInformationResult::$ThirdPartyID` and `$Name`, `PickupDateTimeWindowRow::$TimeFrom` and `$TimeTo`, `ColloArticleRow::$ArticleName` and `$CustomsOptionID`.
- Add: `ShipmentValidator` reports a missing `ArticleName` or `CustomsOptionID` of a `ColloArticleRow` as `article.required`, which the non-null types enforced before.
- Add: `Casts\PlcDecimalCast` reads the `xs:decimal` values `SoapClient` returns as strings (`ColloRow::$Weight`, `ColloArticleRow::$Quantity`, `$ValueOfGoodsPerUnit`, `$ConsumerUnitNetWeight`) as numbers. A value that is not an `xs:decimal` fails hydration, which becomes `PlcResponseException` for shipment-creating operations. Requests are sent unchanged.
- Add: `toObject()` returns a DTO for every PLC operation: new `ImportAddressResult`, `PerformEndOfDayResult`, `PerformEndOfDaySelectResult` (with `errorList` of `ErrorRow`), `CancelShipmentsResult`, `GetAllowedServicesForCountryResult`, `GetAvailableTimeWindowsForPickupOrderResult`, `ImportPickupOrderBusinessResult`, `CancelPickupOrderResult` and `BuildGroupageShipmentResult`.
- **Breaking:** `PostPlcShippingAdapter` requires `Shipment::$reference`, because Post's answer carries no shipment number and cancelling needs the `Number`. A missing or blank reference (`shipment.reference_required`) or one longer than 50 characters (`shipment.reference_length`) throws `ShipmentValidationException` before anything is sent. Add `ShipmentValidator::validateReference()`.
- **Breaking:** the adapter's tracking number per parcel is Post's own parcel number (`NumberTypeID` `213`), with every other code of the parcel in `TrackingNumber::$aliases`. Before, it was the first code, which for product 45 to Germany is the partner's `122201` code. Requires `alexanderpoellmann/shipping-contracts` with `TrackingNumber::$aliases`.
- **Breaking:** a SOAP fault of WCF's dispatcher for a message that never reached the operation (`DeserializationFailed`, `ActionNotSupported` or `InvalidMessage` in the dispatcher namespace, matched by namespace URI and local name) is `PlcCallOutcome::Rejected` instead of `Unknown`. `InternalServiceFault` and `Server` faults stay `Unknown`.
- Fix: when `SoapClient` could not decode the answer to a shipment-creating operation, `PlcResponseException` says that the shipment may exist and must be looked up in PLC before it is sent again, instead of saying that it exists.
- **Breaking:** a profile in `post-plc.profiles` must define `client_id`, `org_unit_id` and `org_unit_guid` itself, all three non-empty; credentials are no longer inherited from the top-level settings. A profile without one throws `InvalidPlcConfiguration` naming the profile and the missing keys. `identifier`, `sandbox` and `endpoints` still fall back to the top-level settings, and the top-level configuration to `services.post-plc.*`. An unknown profile throws `InvalidPlcConfiguration` instead of a plain `InvalidArgumentException`.
- **Breaking:** `client_id` and `org_unit_id` must be digits only, 1 to 2147483647 (`xs:int`), `org_unit_guid` a GUID (`ser:guid`), and `identifier` at most 15 characters. A non-empty value with another format throws `InvalidPlcConfiguration` when the configuration is built, naming the key and the profile but not the value. Empty top-level credentials are still allowed (`isConfigured()` is `false`).
- **Breaking:** `identifier` no longer falls back to `config('app.name')`. It comes from the profile, `post-plc.identifier` or `services.post-plc.identifier`, otherwise it is `null` and `CustomerProduct` is not sent. `LaravelPostPlc::getIdentifier()` and `PlcConfiguration::$identifier` are `?string`.
- Add: `forProfile(string|PlcConfiguration $profile)` on `PostPlcShippingAdapter`, `AllowedServicesResolver`, `ReturnShipmentFactory` and `ReturnLabelService`, returning a new instance that sends with the profile's credentials to its endpoint.
- Add: `ReturnLabelService::factory()`, a `ReturnShipmentFactory` for the profile the service sends to, so that a return row and its endpoint come from the same profile.
- Docs: error answers carry an error label in `pdfData`; every rejected import leaves a codeless error record in PLC that `CancelShipments` cannot find (`SN#10020`); PLC does not enforce unique shipment numbers; `toObject()` and `toData()` do not throw on `errorCode`.

- **Breaking:** remove `PostProductCodes::RetourpaketInternationalStandard` (`66` Retourpaket International Standard). Post's current mapping file no longer lists it; Post gives no date. The code still passes through `ProductCode`.
- **Breaking:** remove `Features::PreferredDate` (`020` Wunschtermin). Post's current mapping file no longer lists it; Post gives no date. The code still passes through `FeatureCode`.
- **Breaking:** remove `Features::ContractPersonalDelivery` (`047` Vertragssendung persönlich), discontinued as of 31.12.2020 (Post's changelog 1.5). The code still passes through `FeatureCode`.
- **Breaking:** remove `PrinterLanguages::PDFZPL2`. Post's current mapping file no longer lists it; Post gives no date. `PostPlcShippingAdapter` accepts PDF, ZPL2 and None.
- **Breaking:** rename `PostProductCodes::Kleinpaket` (legacy code `12`) to `KleinpaketLegacy`. No case is named `Kleinpaket`.
- **Breaking:** `FeatureRow::limitedQuantityDangerousGoods()` takes no argument, and `ShipmentValidator` no longer requires a numeric `Value1` for `074` Gefahrgut - begrenzte Menge (LQ): Post's current mapping file gives it no value.
- **Breaking:** remove `ServiceMethods::ImportPickupOrder` and `ImportPickupOrderRequest`, which are not operations of the PLC service. Use `ImportPickupOrderBusiness`.
- Add: `Features::PostPay` (`201`, Value1–Value5: amount, currency, merchant name, order number, order date).
- Add: `Features::DirectDelivery` (`204` Direkt Zustellung, Value1: locker ID).
- Add: `Features::SundayDelivery` (`205` Sonntagszustellung).
- Add: `Features::AnonymisedLabel` (`206` Anonymisiertes Label).
- Add: `Features::CustomsClearancePddp` (`207` Verzollung PDDP im DL).
- Add: `Features::PickupStationRedirectionBlock` (`209` Umleitungssperre Poststation).
- Add: `PostProductCodes::PaketKompakt` (`17`), offered by PLC for Austria but not yet listed in Post's mapping file; domestic, like `10`.
- Add: `FeatureRow::$Value5` (`AdditionalInformationRow.Value5`, PostPay's order date) and a fifth value parameter on `FeatureRow::make()`; `feature.value_too_long` covers it.
- Add: `ShipmentDocumentEntry::$Reference3`.
- Docs: enum docblocks give Post's current names, such as "Kleinpaket" (`96`) and "Kleinpaket Plus" (`16`), and the value fields of each service. `Features::ReturnReceipt` (`009` Rückschein) stays: Post's changelog 1.7 calls it discontinued as of 01.10.2021, but the current mapping file and `GetAllowedServicesForCountry` still offer it.
- **Breaking:** fix the return fields: `returnMode(ReturnOptions)` is sent as `ReturnOptionID` (Rücksendeoption) and `returnPath(ReturnPaths)` as `ReturnModeID` (Rücksendeweg). They were swapped, so Post read the option as the route and the route as the option. `ShipmentValidator` checks `ReturnDays` against `ReturnOptionID` `AfterDays`. See `UPGRADING.md`.
- **Breaking:** `ShipmentValidator` reports a customs sender without phone or e-mail as `10074` and a customs recipient without them as `10075`, as Post's error list does. The two codes were swapped.
- **Breaking:** a product that `GetAllowedServicesForCountry` does not return is reported as `10056` ("Versandprodukt … kann für das Zielland … nicht genutzt werden") instead of `10055`.
- **Breaking:** a missing or invalid amount is reported as `feature.amount_required` (value `011`, insurance `063`, PostPay `201`) or `10038` (cash on delivery `006`, `022`), and a missing or invalid currency as `feature.currency_required`, instead of `10067` and `10068`, which Post uses for other rules.
- **Breaking:** `ShipmentValidator` rejects cash on delivery above EUR 25,000.00 (`10038`) and value shipments above EUR 10,000.00 (`10039`), for amounts in EUR.
- **Breaking:** `ShipmentValidator` rejects a customs article value of `0` or less (`10097`); a missing value stays `10076`.
- **Breaking:** `ShipmentValidator` rejects Wunsch-Zeitfenster (`118`) without Wunsch-Tag (`143`) (`10048`).
- **Breaking:** `ShipmentValidator` rejects Same Day (`64`) with Fresh (`116`) without the recipient's phone and e-mail (`10071`).
- **Breaking:** `ShipmentValidator` rejects Wertpaket Premium (`97`) with more than one parcel (`10098`) or without the recipient's e-mail (`10099`).
- **Breaking:** `ShipmentValidator` requires PostPay's (`201`) amount, currency, merchant name, order number and order date (`Y-m-d`, `feature.date_format`), and Direkt Zustellung's (`204`) locker ID.
- **Breaking:** `ShipmentValidator` reports a `ColloCodeRow` without `Code` in a request's `ColloCodeList` as `10008`.
- **Breaking:** `PickupOrderValidator` reports a missing `TimeFrom` or `TimeTo` of `PickupDateTimeWindow` as `10089`, and an empty entry in `ShipmentNumberList` as `10090`.
- **Breaking:** `PickupOrderValidator` reports a `PickupDateTimeWindow` `Date` that is not in the PLC date format as Post's `10089`; the package's own code for it is gone. See `UPGRADING.md`.
- **Breaking:** `ReturnLabelService::createLabel()` and `createQr()` reject a row whose `ClientID`, `OrgUnitID` or `OrgUnitGuid` differ from the service's profile (`shipment.credentials_mismatch`) before sending. The message names the field, not the value.
- Change: `PickupOrderValidator` no longer limits `NumberOfPackages` to 5; Post's file gives no upper limit. It must still be a positive whole number (`10090`).
- Change: pickup `Reference1` and `Reference2` may have up to 100 characters, as Post's file states, instead of 45.
- Add: `PlcRequestException::fromErrorAnswer(PlcResponse $response)` reads `errorCode` and `errorMessage` from the answer; the three-argument form keeps working.
- Docs: the README lists the Post codes the validators report, with Post's text, and says that `PerformEndOfDay` fails with `SN#10120` when no shipment has all its labels printed.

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
