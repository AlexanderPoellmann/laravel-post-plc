# Changelog

All notable changes to `laravel-post-plc` are documented in this file.

## Unreleased

## 0.5.1 - 2026-12-25

Before you upgrade:

- `TrackingFeedBatch::$DebitorPayer` is now `?string`: check code that passes it where a string is required ([README](README.md#reading-a-feed-file)).

### Fixed

- `TrackingFeedFetcher` downloads the files of the live feed, named `POSTTRACK_<debtor>_<YYYYMMDDhhmmss>_TE.xml`. In 0.5.0 it accepted only `POSTAG_`, so it listed every real file as ignored. Both prefixes are accepted, and files are ordered by the timestamp in the name, whatever the prefix ([README](README.md#the-rules-of-the-feed)).
- `TrackingFeedParser` reads a header with an empty `DebitorPayer`, in every file, instead of throwing `batch 1: missing DebitorPayer`. `TrackingFeedBatch::$DebitorPayer` is therefore `?string`, `null` when the element is empty; the file name carries the debtor number. A header without the element still throws `InvalidTrackingFeedFile`.
- `TrackingFeedFetcher::fake()->queueFile()` accepts `POSTTRACK_` names, and its error message names both prefixes.

## 0.5.0 - 2026-12-15

### Added

- `Tracking\Feed\TrackingFeedFetcher` downloads the tracking feed over SFTP within Austrian Post's connection rules; `post-plc:tracking-feed:unblock` clears the block after a refused key. Needs `phpseclib/phpseclib` ^3 ([README](README.md#tracking-feed-over-sftp)).
- `Tracking\Feed\TrackingFeedParser` reads the feed's XML files (version 2) into batches and events, and rejects incomplete files ([README](README.md#reading-a-feed-file)).
- `TrackingFeedFetcher::fake()` for tests ([README](README.md#faking-the-tracking-feed)).

## 0.4.0 - 2026-12-11

### Added

- `Tracking\ParcelTracker` looks up parcels in Austrian Post's tracking web service, with a cache, an hourly request limit and a fake for tests ([README](README.md#tracking-parcels)).

## 0.3.0 - 2026-12-09

Before you upgrade:

- Endpoints are service addresses and must use `https` ([UPGRADING](UPGRADING.md#the-endpoints-are-service-addresses-and-use-https)).
- Failed calls have an outcome: resend when `isSafeToResend()` is true; after `Rejected`, fix the cause first ([UPGRADING](UPGRADING.md#plcrequestexception-has-an-outcome)).
- Handle `PlcResponseException`: PLC responded to a shipment-creating call, but the response could not be read ([UPGRADING](UPGRADING.md#plcresponseexception-and-plcrequestexceptionresponse)).
- Return option and return route are sent in the right fields; drain queued or stored 0.2.x rows ([UPGRADING](UPGRADING.md#return-option-and-return-route-are-sent-in-the-right-fields)).
- A parcel's tracking number is its parcel number; other tracking codes are aliases ([UPGRADING](UPGRADING.md#tracking-numbers-of-parcels-with-several-codes)).
- Dates are sent as `xs:dateTime` in Austrian local time ([UPGRADING](UPGRADING.md#dates-are-sent-as-xsdatetime-in-austrian-local-time)).
- Profiles set their own credentials, credential formats are checked, and configuration values are parsed strictly ([profiles](UPGRADING.md#profiles-no-longer-inherit-credentials), [formats](UPGRADING.md#credential-formats-are-validated), [strict values](UPGRADING.md#configuration-values-are-parsed-strictly)).
- `ricorocks-digital-agency/soap` is gone and `shipping-contracts` is `^0.1` ([UPGRADING](UPGRADING.md#dependencies)).

### Breaking

- Call PLC through a native `SoapClient` transport instead of `ricorocks-digital-agency/soap`, which was removed ([UPGRADING](UPGRADING.md#ricorocks-digital-agencysoap-was-removed)).
- `request()` and `getResponse()` return `PlcResponse`, and `PlcTransport::call()` has a new signature ([UPGRADING](UPGRADING.md#custom-transports-plctransportcall)).
- `SoapClient` uses `SOAP_SINGLE_ELEMENT_ARRAYS`, so a one-item list is a one-element array ([UPGRADING](UPGRADING.md#request-and-getresponse-return-plcresponse)).
- `post-plc.endpoints.*` are service addresses; a WSDL address, a value without a host or plain `http` throws `InvalidPlcConfiguration` ([UPGRADING](UPGRADING.md#the-endpoints-are-service-addresses-and-use-https)).
- A `SoapFault` becomes `PlcRequestException`, with the fault code as `errorCode` and the fault as the previous exception.
- `PlcRequestException` has an `$outcome` (`NotSent`, `Rejected`, `Unknown`) and no longer means that PLC did not carry out the request ([UPGRADING](UPGRADING.md#plcrequestexception-has-an-outcome)).
- Add `PlcResponseException`, thrown with the complete response and every tracking code when the response to a shipment-creating call cannot be read ([UPGRADING](UPGRADING.md#plcresponseexception-and-plcrequestexceptionresponse)).
- An empty response to any other operation throws `PlcRequestException` with the `errorCode` `PlcRequestException::EMPTY_RESPONSE` instead of returning a `null` result.
- `ReturnLabelService::createLabel()` and `createQr()` throw `PlcRequestException` when the response carries an `errorCode`.
- Rename `DataTransferObjects\ColloCode` to `ColloCodeRow`, without an alias ([UPGRADING](UPGRADING.md#collocode-is-now-collocoderow)).
- Response DTO properties are nullable where the schema allows nil ([UPGRADING](UPGRADING.md#response-dto-properties-are-nullable-where-the-schema-allows-nil)).
- `PostPlcShippingAdapter` requires `Shipment::$reference` ([UPGRADING](UPGRADING.md#the-shipping-adapter-requires-a-reference)).
- The adapter's tracking number is the parcel number (`NumberTypeID` `213`), with the parcel's other codes in `TrackingNumber::$aliases` ([UPGRADING](UPGRADING.md#tracking-numbers-of-parcels-with-several-codes)).
- Each profile must set `client_id`, `org_unit_id` and `org_unit_guid`; an unknown profile throws `InvalidPlcConfiguration` ([UPGRADING](UPGRADING.md#profiles-no-longer-inherit-credentials)).
- Credentials and `identifier` are checked against the PLC schema, and every call checks that the credentials are set ([UPGRADING](UPGRADING.md#credential-formats-are-validated)).
- Booleans and whole numbers in the configuration are parsed strictly, an array or object where a scalar belongs throws, and a blank value counts as unset ([UPGRADING](UPGRADING.md#configuration-values-are-parsed-strictly)).
- `identifier` no longer falls back to `config('app.name')` ([UPGRADING](UPGRADING.md#identifier-no-longer-defaults-to-appname)).
- Remove the cases for codes the PLC mapping file no longer lists or marks discontinued: product `66`, services `020` and `047`, and `PDFZPL2` ([UPGRADING](UPGRADING.md#products-services-and-printer-languages-follow-the-plc-mapping-file)).
- Rename `PostProductCodes::Kleinpaket` (legacy code `12`) to `KleinpaketLegacy`.
- `FeatureRow::limitedQuantityDangerousGoods()` takes no argument, because the mapping file gives `074` no value.
- Remove `ServiceMethods::ImportPickupOrder` and `ImportPickupOrderRequest`, which are not PLC operations; use `ImportPickupOrderBusiness`.
- Fix the return fields: `returnMode()` is sent as `ReturnOptionID` and `returnPath()` as `ReturnModeID` ([UPGRADING](UPGRADING.md#return-option-and-return-route-are-sent-in-the-right-fields)).
- Validator codes follow the PLC error list: `10074` and `10075` swap, `10056` replaces `10055`, package codes replace `10067` and `10068` ([UPGRADING](UPGRADING.md#validator-codes-follow-the-plc-error-list)).
- The validators reject more input before sending: amounts, service combinations, PostPay and Direkt Zustellung values, dates, pickup times and return credentials ([code table](README.md#validate-before-sending)).
- `new LaravelPostPlc()` without a transport resolves `PlcTransport` from the container for each call ([UPGRADING](UPGRADING.md#custom-transports-plctransportcall)).

### Added

- The PLC WSDL and XSDs are bundled and loaded locally; `PLC_WSDL` selects another copy ([UPGRADING](UPGRADING.md#the-wsdl-is-bundled)).
- `post-plc.soap` settings for the connect timeout, the read timeout and tracing ([UPGRADING](UPGRADING.md#new-soap-settings)).
- `LaravelPostPlc::fake()` and `Testing\FakePlcTransport` for application tests ([README](README.md#testing-your-application)).
- `PlcRequestException::isSafeToResend()`, `mayHaveChangedState()` and `mayHaveCreatedShipment()`, and `ServiceMethods::isReadOnly()` ([README](README.md#errors-and-recovery)).
- `PlcRequestException::fromErrorResponse()` builds the exception for a response with an `errorCode` ([UPGRADING](UPGRADING.md#plcrequestexceptionfromerrorresponse-for-your-own-error-checks)).
- `forProfile()` on `PostPlcShippingAdapter`, `AllowedServicesResolver`, `ReturnShipmentFactory` and `ReturnLabelService`, and `ReturnLabelService::factory()` ([UPGRADING](UPGRADING.md#the-services-have-forprofile)).
- `toObject()` returns a DTO for every operation, with nine new `…Result` DTOs ([UPGRADING](UPGRADING.md#toobject-covers-every-operation)).
- `Casts\PlcDecimalCast` reads the `xs:decimal` values of responses as numbers.
- `DocumentDate` and the pickup `Date` accept `DateTimeInterface`.
- `Features::PostPay` (`201`), `DirectDelivery` (`204`), `SundayDelivery` (`205`), `AnonymizedLabel` (`206`), `CustomsClearancePddp` (`207`), `PickupStationRedirectionBlock` (`209`) and `PostProductCodes::PaketKompakt` (`17`).
- `FeatureRow::$Value5`, with a fifth value parameter on `FeatureRow::make()`, and `ShipmentDocumentEntry::$Reference3`.
- `ShipmentValidator` reports a missing `ArticleName` or `CustomsOptionID` as `article.required`.
- Contract tests run requests and responses through `SoapClient` on the bundled schema; a weekly workflow checks the live WSDL for changes.

### Changed

- Dates are converted to `post-plc.timezone` and sent without an offset.
- `PickupOrderValidator` no longer limits `NumberOfPackages` to 5.
- Pickup `Reference1` and `Reference2` may have up to 100 characters instead of 45.
- Require `alexanderpoellmann/shipping-contracts` `^0.1` instead of `dev-main`, with Composer's default stability.
- A profile name that contains a dot throws `InvalidPlcConfiguration`.
- `AllowedServicesResolver::forCountries()` throws `InvalidArgumentException` for a country that is not a string, instead of a `TypeError`.
- The bundled WSDL is cached in memory only, so a worker does not read an older schema from the disk cache after an upgrade.

### Fixed

- The `FeatureRow` amount helpers send a float rounded to cents, independent of PHP's `precision` setting; `NAN` and `INF` throw `InvalidArgumentException`.
- Dates are sent as `2025-01-31T13:00:00` instead of `2025-01-31 13:00:00`, which the PLC schema does not allow.

### Docs

- Document error labels, error records and duplicate shipment numbers in PLC ([README](README.md#error-responses-and-error-records)).
- Document the PLC error codes the validators report ([README](README.md#validate-before-sending)).

## 0.2.0 - 2026-12-08

- Fix: read tracking codes from `ColloCodeRow`, the item element of `ArrayOfColloCodeRow` in the PLC schema. Before this, every successful `ImportShipment*`/`CompleteGroupageShipment` response failed to hydrate after the shipment had been created.
- Fix: send the org unit GUID of `ShipmentRow` as `OrgUnitGuid`, the element name in the PLC schema (https://plc.post.at/Post.Webservice/ShippingService.svc?xsd=xsd0, complexType `ShipmentRow`). The schema has no `OrgUnitGUID`, and because SOAP element names are case-sensitive, `ImportShipment` failed with `SN#10005 "Ungültige KundenID"`. `ShipmentRow::from()` still accepts stored rows with the `OrgUnitGUID` key; if both keys are present, `OrgUnitGuid` wins.
- Add a scoped `PostPlcShippingAdapter` implementing the shared `Carrier` and `CreatesShipments` capabilities, discoverable through `shipping.adapters` without global interface bindings.
- Keep product and printer configuration native to PLC, validate before import, normalize tracking and PDF/ZPL results, and cover adapter failures, profiles and scope isolation with regression tests.
- Fix unknown product/feature hydration through Spatie Data and normalize wrapped SOAP response collections.
- Refresh cached capability results on fresh lookups and surface PLC discovery errors without caching them.
- Normalize merchant policy codes, honor available fallback products, and scope policy instances to requests/jobs.
- Supply PDF printer defaults and explicit parcel data for returns; support Business Paketmarke QR requests.
- Complete v2 printer formats and correct insurance and German poste-restante validation against the workbook.
- Expand regression coverage and enforce LF line endings for consistent Pint checks on Windows and Linux.
- Update protocol coverage to Austrian Post PLC API v2.0 (2025-02-26).
- Add `ImportShipmentReturnImage`, `ImportShipmentForce`, `ImportPickupOrderBusiness`, `BuildGroupageShipment`, and `CompleteGroupageShipment` support while retaining the old pickup method for compatibility.
- Add all 22 current PLC product codes and all 49 current additional-service codes; retain four legacy product codes for existing contracts.
- Add forward-compatible `ProductCode` and `FeatureCode` value objects so new server-advertised codes can be used before a package release adds an enum constant.
- Add v2.0 shipment/importer/address/document/groupage fields and exact wire-name mappings such as `OrgUnitGUID` and `SecurePickupLocationTypeID`.
- Add return shipment and return-label helpers, including QR returns through `ImportShipmentAndGenerateBarcode`.
- Expand allowed-service discovery into a typed capability catalog with names, sorting, contract-product metadata, feature names and configurable caching.
- Add merchant service policy for enabled/disabled products/features and per-country preferred products.
- Add named PLC profiles for multi-store, multi-tenant and multiple-contract applications.
- Correct API v2.0 field-length validation for addresses, article names and tracking codes.
- Fix the Dependabot auto-merge repository condition and stale issue-template repository links inherited from the package skeleton.
- Add Pest coverage for API v2.0 catalogs, serialization, capabilities, caching, profiles, merchant policy and return workflows.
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

> Note, added with 0.3.0: some entries in this section did not hold for the 0.2.0 release. The mappings were not all exact wire names: `OrgUnitGUID` is not an element of the PLC schema (0.2.0 sends `OrgUnitGuid`, see the second entry), and `returnMode()` and `returnPath()` filled `ReturnModeID` and `ReturnOptionID` the wrong way round (fixed in 0.3.0). The "old pickup method" `ImportPickupOrder` is not a PLC operation, so it could not be called successfully (removed in 0.3.0). The "current" codes included ones that the PLC mapping file no longer lists or that Austrian Post has discontinued: product `66`, additional services `020` and `047`, and printer language `PDFZPL2` (removed in 0.3.0).
