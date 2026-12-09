# PLC wire contract fixtures

These files let the contract tests in `tests/Contract` run the package's real request path through PHP's `SoapClient` in WSDL mode, without network access. `PlcSoapFake` binds a `SoapClientFactory` that hands the package's transport a `CapturingSoapClient` (`tests/Support/Soap`). The client loads the bundled `resources/wsdl/ShippingService.wsdl` with the options of the package's default factory and points the service location at `http://127.0.0.1:9/`, so no request can reach Post. Every request needs a queued response; an empty queue throws.

The WSDL and XSD set is the one the package ships and uses at runtime: `resources/wsdl/` in the repository root. Its origin, the changes made to it and how to refresh it are described in `resources/wsdl/README.md`.

`schema.xsd` is a small entry schema that imports `resources/wsdl/ShippingService.xsd0.xsd`. The tests validate captured SOAP bodies against it with `DOMDocument::schemaValidate()`.

## `samples/`: Post's example messages

| Local file | Source |
|---|---|
| `samples/request.txt` | `https://assets.post.at/-/media/Dokumente/De/Geschaeftlich/Versenden/Paket/request.txt` |
| `samples/result.txt` | `https://assets.post.at/-/media/Dokumente/De/Geschaeftlich/Versenden/Paket/result.txt` |

Changes made:

- LF line endings in both files.
- `result.txt`: the base64 `pdfData` (about 195 KB) is replaced by `JVBERi0xLjQK` (`%PDF-1.4` and a newline), which is still valid base64. `zplLabelData` is `nil` in the sample, so there was nothing to truncate. The structure and every other element are unchanged, including the collo codes.
- `request.txt`: the credentials are replaced by the fictional test credentials: `ClientID` `-1` → `123456`, `OrgUnitID` `1461448` → `654321`, `OrgUnitGuid` `cd96848d-6552-4653-a992-f0f411710fb4` → `00000000-0000-0000-0000-000000000001`. The names and addresses in the sample (`Test Recipient`, `Teststrasse 1`, `test & test`, `Musergasse`) are already placeholders and are unchanged.

## `responses/`: synthetic responses

Hand-written response envelopes, built from the response elements in `ShippingService.xsd0.xsd` and shaped like `samples/result.txt`. Operations whose answer has a list have a `.single.xml` (one item wherever the schema allows a list) and a `.list.xml` (several items); the others (`PerformEndOfDay`, `ImportPickupOrderBusiness`, `CancelPickupOrder`, `BuildGroupageShipment`, `ImportAddress`) have one `.xml`. There is no file for `ImportShipment`, which `samples/result.txt` covers, or for `CancelShipments` and `GetAvailableTimeWindowsForPickupOrder`, whose answers are in `sandbox/`. All data is fictional. `ResponseContractTest` validates every file against the schema.

These files follow the schema, not Post's real answers, which differ in places: Post sends `OUCarrierThirdPartyID` as nil on every collo code (here `OEPAG-DEF`), its second code type is `122201` and comes before the `213` code (here `1` with `CC…AT`), and an empty `FeatureList` is `<FeatureList/>` (here `i:nil`). They are kept because they cover single and list shapes that Post's answers did not produce.

## `sandbox/`: Post's real answers

Requests and responses recorded in Post's PLC sandbox, anonymised. They hold the shapes Post really sends; prefer them when a test is about what Post's answers look like. See `sandbox/README.md`. `SandboxResponseTest` reads them, and some Feature tests do as well.

## Refreshing

For the WSDL and XSD set, see `resources/wsdl/README.md`. For the samples, download both files again, apply the changes listed above, and update this file. After any refresh, run `vendor/bin/pest tests/Contract`.
