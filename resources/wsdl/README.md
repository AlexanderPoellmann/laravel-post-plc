# Bundled PLC WSDL

The package's SOAP transport loads `ShippingService.wsdl` from this directory, so no WSDL or XSD is downloaded from Post at runtime. Set `PLC_WSDL` (`post-plc.soap.wsdl`) to a local path or URL to use another copy, for example `https://plc.post.at/Post.Webservice/ShippingService.svc?wsdl`.

The same files are used by the package's contract tests and by the live drift check. There is no second copy in `tests/`.

Downloaded on 2026-12-08 from Austrian Post's production service:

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

The set was collected by following every `wsdl:import/@location`, `xsd:import/@schemaLocation` and `xsd:include/@schemaLocation` from the root WSDL. The sandbox WSDL (`https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc?wsdl`) references the same nine documents; apart from the host they are identical, so only the production set is stored.

Changes made to the downloaded documents:

- every `location`/`schemaLocation` of an import was rewritten to the local file name above, so the set loads offline;
- pretty-printed (`DOMDocument::formatOutput`), LF line endings;
- nothing else. The service address (`soap:address`) still names `https://plc.post.at/Post.Webservice/ShippingService.svc/secure`. The transport always sends the configured endpoint (`post-plc.endpoints.*`) as `SoapClient`'s `location`, so the sandbox uses the same files.

## Refreshing

In a clone of the repository:

1. Run the live drift check. It downloads the production set, applies the same rewriting and compares it with this directory:

   ```bash
   vendor/bin/pest --group=live
   ```

   The `live` group needs network access and is excluded from the default test run.

2. If it reports differences, download the set again with `WsdlDocumentSet` (`tests/Support/Soap`), for example from a scratch script under `build/`:

   ```php
   use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\WsdlDocumentSet;

   WsdlDocumentSet::download('https://plc.post.at/Post.Webservice/ShippingService.svc?wsdl')
       ->writeTo('resources/wsdl');
   ```

   Compare the sandbox set the same way (`WsdlDocumentSet::download(<sandbox URL>)->withNormalizedHost()->differencesTo(...)`), update the download date above, and run `vendor/bin/pest tests/Contract`.
