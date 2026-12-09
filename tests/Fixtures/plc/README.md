# PLC wire contract fixtures

The contract tests in `tests/Contract` run the package's request path through PHP's `SoapClient` in WSDL mode, without network access. `PlcSoapFake` binds a `SoapClientFactory` that gives the package's transport a `CapturingSoapClient` (`tests/Support/Soap`). The client loads the bundled `resources/wsdl/ShippingService.wsdl` with the options of the package's default factory and sends to `http://127.0.0.1:9/`, so no request reaches PLC. Every request needs a queued response; an empty queue throws.

The WSDL and XSD set is the one the package ships and uses at runtime, in `resources/wsdl/`. `resources/wsdl/README.md` describes its origin, the changes made to it and how to refresh it.

`schema.xsd` is a small entry schema that imports `resources/wsdl/ShippingService.xsd0.xsd`. The tests validate captured SOAP bodies against it with `DOMDocument::schemaValidate()`.

## `samples/`: the PLC example messages

| Local file | Source |
|---|---|
| `samples/request.txt` | `https://assets.post.at/-/media/Dokumente/De/Geschaeftlich/Versenden/Paket/request.txt` |
| `samples/result.txt` | `https://assets.post.at/-/media/Dokumente/De/Geschaeftlich/Versenden/Paket/result.txt` |

Changes made:

- LF line endings in both files.
- `result.txt`: the base64 `pdfData` (about 195 KB) is replaced by `JVBERi0xLjQK` (`%PDF-1.4` and a newline), which is still valid base64. `zplLabelData` is `nil` in the sample. The structure and every other element are unchanged, including the tracking codes.
- `request.txt`: the sample's `ClientID`, `OrgUnitID` and `OrgUnitGuid` are replaced by the fictional test credentials `123456`, `654321` and `00000000-0000-0000-0000-000000000001`. The names and addresses in the sample (`Test Recipient`, `Teststrasse 1`, `test & test`, `Musergasse`) are already placeholders and are unchanged.

## `responses/`: synthetic responses

Hand-written response envelopes, built from the response elements in `ShippingService.xsd0.xsd` and shaped like `samples/result.txt`. Operations whose response has a list have a `.single.xml` (one item wherever the schema allows a list) and a `.list.xml` (several items); the others (`PerformEndOfDay`, `ImportPickupOrderBusiness`, `CancelPickupOrder`, `BuildGroupageShipment`, `ImportAddress`) have one `.xml`. There is no file for `ImportShipment`, which `samples/result.txt` covers, or for `CancelShipments` and `GetAvailableTimeWindowsForPickupOrder`, whose responses are in `sandbox/`. All data is fictional. `ResponseContractTest` validates every file against the schema.

These files follow the schema, not the real PLC responses, which differ in places. PLC sends `OUCarrierThirdPartyID` as nil on every tracking code (here `OEPAG-DEF`), its second code type is `122201` and comes before the `213` code (here `1` with `CC…AT`), and an empty `FeatureList` is `<FeatureList/>` (here `i:nil`). The files cover single and list shapes that the recorded responses do not.

## `sandbox/`: real PLC responses

Requests and responses recorded in the PLC sandbox, anonymized. They hold the shapes PLC really sends; prefer them when a test is about what a PLC response looks like. See `sandbox/README.md`. `SandboxResponseTest` reads them, and some Feature tests do as well.

## Refreshing

For the WSDL and XSD set, see `resources/wsdl/README.md`. For the samples, download both files again, apply the changes listed above, and update this file. After any refresh, run `vendor/bin/pest tests/Contract`.
