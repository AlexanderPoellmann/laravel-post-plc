# Upgrading

The package is pre-1.0, so a minor release can contain breaking changes. Each section lists what to change when moving between two versions. Newer sections come first.

## From 0.1.x to 0.2.0

### The endpoints are service addresses

`post-plc.endpoints.production` and `post-plc.endpoints.sandbox` (`PLC_ENDPOINT`, `PLC_SANDBOX_ENDPOINT`, and `endpoints` in a profile) are now the PLC **service addresses**. They are sent as `SoapClient`'s `location`:

| | Before | Now |
|---|---|---|
| production | `https://plc.post.at/Post.Webservice/ShippingService.svc?wsdl` | `https://plc.post.at/Post.Webservice/ShippingService.svc/secure` |
| sandbox | `https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc?wsdl` | `https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc/secure` |

A value that still ends in `?wsdl` is not converted. It throws `InvalidPlcConfiguration` when the configuration loads, with a message that names the value and the expected form. Check your `.env`, a published `config/post-plc.php` and every profile's `endpoints`. If you never set these values, there is nothing to do.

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

`PlcResponse` also has `method`, `location` and `trackingCodes()`. `toArray()`, `toCollection()`, `toData()` and `toObject()` on the client are unchanged.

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

`$location` is the service address. Return `new PlcResponse($method, $location, $result)` and throw `PlcRequestException` when the call fails. To change only how `SoapClient` is built, bind your own `AlexanderPoellmann\LaravelPostPlc\Contracts\SoapClientFactory` instead.

The test helper `FakePlcTransport` moved from the package's tests to `AlexanderPoellmann\LaravelPostPlc\Testing\FakePlcTransport`. Its calls are recorded under `location` instead of `endpoint`.

### `PlcResponseException` and `PlcRequestException::$response`

Once Post has answered `ImportShipment`, `ImportShipmentAndGenerateBarcode`, `ImportShipmentReturnImage`, `ImportShipmentForce` or `CompleteGroupageShipment`, the shipment exists. If the answer cannot be turned into DTOs or labels, `toObject()`, `toData()`, `PostPlcShippingAdapter::createShipment()` and both `ReturnLabelService` methods now throw `PlcResponseException`. It carries the complete response and every tracking code found. Do not retry on it: recover the label from `$exception->response` (see "Errors and recovery" in the README).

Invalid base64 PDF data in the adapter used to throw `PlcRequestException` with the error code `invalid_label_data`; it now throws `PlcResponseException`, because the shipment already exists.

`PlcRequestException` has a new optional `$response` (`?PlcResponse`). It is set when Post answered with an `errorCode`. The constructor's existing three arguments are unchanged.

`ReturnLabelService::createLabel()` and `createQr()` now throw `PlcRequestException` when the response contains an `errorCode`, as the adapter does. Before, they returned the DTO and left the check to the caller.
