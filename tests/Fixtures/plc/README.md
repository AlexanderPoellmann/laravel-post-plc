# PLC wire contract fixtures

These files let the contract tests in `tests/Contract` run the package's real request path through PHP's `SoapClient` in WSDL mode, without network access. `CapturingSoapClient` (`tests/Support/Soap`) loads `wsdl/ShippingService.wsdl` and points the service location at `http://127.0.0.1:9/`, so no request can reach Post.

Downloaded on 2026-12-08.

## `wsdl/`: Post's WSDL and XSD set

| Local file | Source |
|---|---|
| `ShippingService.wsdl` | `https://plc.post.at/Post.Webservice/ShippingService.svc?wsdl` |
| `ShippingService.wsdl0.wsdl` | `https://plc.post.at/Post.Webservice/ShippingService.svc?wsdl=wsdl0` |
| `ShippingService.wsdl1.wsdl` | `https://plc.post.at/Post.Webservice/ShippingService.svc?wsdl=wsdl1` |
| `ShippingService.wsdl2.wsdl` | `https://plc.post.at/Post.Webservice/ShippingService.svc?wsdl=wsdl2` |
| `ShippingService.xsd0.xsd` | `https://plc.post.at/Post.Webservice/ShippingService.svc?xsd=xsd0` (namespace `http://post.ondot.at`) |
| `ShippingService.xsd1.xsd` | `https://plc.post.at/Post.Webservice/ShippingService.svc?xsd=xsd1` (`http://schemas.microsoft.com/2003/10/Serialization/`) |
| `ShippingService.xsd2.xsd` | `https://plc.post.at/Post.Webservice/ShippingService.svc?xsd=xsd2` (`http://schemas.microsoft.com/2003/10/Serialization/Arrays`) |
| `ShippingService.xsd3.xsd` | `https://plc.post.at/Post.Webservice/ShippingService.svc?xsd=xsd3` (`http://Core.Model`) |
| `ShippingService.xsd4.xsd` | `https://plc.post.at/Post.Webservice/ShippingService.svc?xsd=xsd4` (`http://schemas.datacontract.org/2004/07/Post.Webservice`) |

The set was collected by following every `wsdl:import/@location`, `xsd:import/@schemaLocation` and `xsd:include/@schemaLocation` from the root WSDL. The sandbox WSDL (`https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc?wsdl`) references the same nine documents; after replacing the endpoint base URL they are identical to the production set, so only the production set is stored.

Changes made to the downloaded documents:

- pretty-printed (`DOMDocument::formatOutput`), LF line endings;
- every `location`/`schemaLocation` of an import rewritten to the local file name above;
- nothing else. The service address (`soap:address`) still names `https://plc.post.at/Post.Webservice/ShippingService.svc/secure`.

`schema.xsd` is a small entry schema that imports `wsdl/ShippingService.xsd0.xsd`. The tests validate captured SOAP bodies against it with `DOMDocument::schemaValidate()`.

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

Hand-written response envelopes for the operations whose responses the package hydrates, built from the response elements in `ShippingService.xsd0.xsd` and shaped like `samples/result.txt`. Each operation has a `.single.xml` (one item wherever the schema allows a list) and a `.list.xml` (several items). All data is fictional. `ResponseContractTest` validates every file against the schema.

## Refreshing

1. Run the drift check, which downloads the production set and compares it with `wsdl/` after normalising the host and the import locations:

   ```bash
   vendor/bin/pest --group=live
   ```

   The `live` group needs network access and is excluded from the default test run in `phpunit.xml.dist`.

2. If it reports differences, download the set again with `WsdlDocumentSet` (it applies the same import rewriting and pretty-printing), for example from a scratch script under `build/`:

   ```php
   use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\WsdlDocumentSet;

   WsdlDocumentSet::download('https://plc.post.at/Post.Webservice/ShippingService.svc?wsdl')
       ->writeTo('tests/Fixtures/plc/wsdl');
   ```

   Compare the sandbox set the same way (`WsdlDocumentSet::download(<sandbox URL>)->withNormalisedHost()->differencesTo(...)`) before committing, update the download date above, and run `vendor/bin/pest tests/Contract`.

3. For the samples, download both files again, apply the changes listed above, and update this file.
