<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Contracts\SoapClientFactory;
use AlexanderPoellmann\LaravelPostPlc\Enums\PlcCallOutcome;
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcRequestException;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\ShipmentFixtures;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\CapturingSoapClient;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\PlcSoapFake;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\RecordingSoapClientFactory;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\ScriptedPlcSoapClient;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\ScriptedSoapClient;
use AlexanderPoellmann\LaravelPostPlc\Transport\PlcResponse;
use AlexanderPoellmann\LaravelPostPlc\Transport\SoapPlcTransport;
use AlexanderPoellmann\Shipping\Data\Shipment;

const WCF_DISPATCHER = 'http://schemas.microsoft.com/net/2005/12/windowscommunicationfoundation/dispatcher';

/** A shipment SoapClient cannot encode: its number is not UTF-8. */
const INVALID_UTF8_SHIPMENT = ['row' => ['Number' => "SHIPMENT-\xFF"]];

/** @param  array<string, mixed>|null  $payload */
function outcomeOf(SoapClient $client, ServiceMethods $method, bool $trace = false, ?array $payload = null): PlcRequestException
{
    $payload ??= $method === ServiceMethods::ImportShipment ? ['row' => []] : [];

    return expectPlcRequestException(fn () => (new SoapPlcTransport(new RecordingSoapClientFactory($client), trace: $trace))->call(TEST_LOCATION, $method, $payload));
}

function soapFaultEnvelope(string $faultCode, string $namespaces = ''): string
{
    return CapturingSoapClient::envelope(sprintf(
        '<s:Fault><faultcode%s>%s</faultcode><faultstring xml:lang="de-AT">Der Vorgang konnte nicht ausgeführt werden.</faultstring></s:Fault>',
        $namespaces,
        $faultCode,
    ));
}

dataset('a shipment-creating and another operation', [
    'ImportShipment' => [ServiceMethods::ImportShipment],
    'PerformEndOfDay' => [ServiceMethods::PerformEndOfDay],
]);

it('classifies a fault of the HTTP layer by its message', function (string $message, PlcCallOutcome $outcome, ServiceMethods $method): void {
    $client = ScriptedPlcSoapClient::failingWith($message);
    $exception = outcomeOf($client, $method);

    expect($client->sent)->toHaveCount(1)
        ->and($exception->errorCode)->toBe('HTTP')
        ->and($exception->errorMessage)->toBe($message)
        ->and($exception->outcome)->toBe($outcome)
        ->and($exception->mayHaveCreatedShipment())->toBe($outcome === PlcCallOutcome::Unknown && $method->createsShipment());
})->with([
    'unparsable URL' => ['Unable to parse URL', PlcCallOutcome::NotSent],
    'unknown protocol' => ['Unknown protocol. Only http and https are allowed.', PlcCallOutcome::NotSent],
    'no SSL support' => ['SSL support is not available in this build', PlcCallOutcome::NotSent],
    'connection refused, connect timeout or TLS handshake' => ['Could not connect to host', PlcCallOutcome::NotSent],
    'sending failed' => ['Failed Sending HTTP SOAP request', PlcCallOutcome::NotSent],
    'no stream' => ['Failed to create stream', PlcCallOutcome::NotSent],
    'read timeout' => ['Error Fetching http headers', PlcCallOutcome::Unknown],
    'body cut off' => ['Error Fetching http body, No Content-Length, connection closed or chunked data', PlcCallOutcome::Unknown],
    'unknown encoding' => ['Unknown Content-Encoding', PlcCallOutcome::Unknown],
    'broken compression' => ['Can\'t uncompress compressed response', PlcCallOutcome::Unknown],
    'redirect loop' => ['Redirection limit reached, aborting', PlcCallOutcome::Unknown],
])->with('a shipment-creating and another operation');

it('classifies an HTTP error status without a SOAP response by the status line', function (string $statusLine, PlcCallOutcome $outcome, ServiceMethods $method): void {
    $reasonPhrase = (string) preg_replace('#^HTTP/1\.1 \d{3} ?#', '', $statusLine);
    $client = ScriptedPlcSoapClient::failingWith($reasonPhrase, $statusLine."\r\nContent-Type: text/html\r\nContent-Length: 0");
    $exception = outcomeOf($client, $method);

    expect($exception->errorCode)->toBe('HTTP')
        ->and($exception->outcome)->toBe($outcome)
        ->and($exception->mayHaveCreatedShipment())->toBe($outcome === PlcCallOutcome::Unknown && $method->createsShipment());
})->with([
    '401' => ['HTTP/1.1 401 Unauthorized', PlcCallOutcome::Rejected],
    '403' => ['HTTP/1.1 403 Forbidden', PlcCallOutcome::Rejected],
    '404' => ['HTTP/1.1 404 Not Found', PlcCallOutcome::Rejected],
    '405' => ['HTTP/1.1 405 Method Not Allowed', PlcCallOutcome::Rejected],
    '415' => ['HTTP/1.1 415 Unsupported Media Type', PlcCallOutcome::Rejected],
    '408' => ['HTTP/1.1 408 Request Timeout', PlcCallOutcome::Unknown],
    '429' => ['HTTP/1.1 429 Too Many Requests', PlcCallOutcome::Unknown],
    '500' => ['HTTP/1.1 500 Internal Server Error', PlcCallOutcome::Unknown],
    '502' => ['HTTP/1.1 502 Bad Gateway', PlcCallOutcome::Unknown],
    '503' => ['HTTP/1.1 503 Service Unavailable', PlcCallOutcome::Unknown],
    '504' => ['HTTP/1.1 504 Gateway Timeout', PlcCallOutcome::Unknown],
])->with('a shipment-creating and another operation');

it('treats an HTTP error as unknown when the status line cannot be found', function (?string $headers): void {
    $exception = outcomeOf(ScriptedPlcSoapClient::failingWith('Forbidden', $headers), ServiceMethods::ImportShipment);

    expect($exception->outcome)->toBe(PlcCallOutcome::Unknown)
        ->and($exception->mayHaveCreatedShipment())->toBeTrue();
})->with([
    'no headers' => [null],
    // The headers of an earlier response carry another reason phrase.
    'headers of an earlier call' => ["HTTP/1.1 200 OK\r\nContent-Type: text/xml"],
    'no status line' => ['Content-Type: text/html'],
]);

it('treats an HTTP layer that returns no response and no fault as unknown', function (ServiceMethods $method): void {
    $exception = outcomeOf(new ScriptedPlcSoapClient(static fn (): ?string => null), $method);

    expect($exception->errorCode)->toBe('Client')
        ->and($exception->errorMessage)->toBe('SoapClient::__doRequest() returned non string value')
        ->and($exception->outcome)->toBe(PlcCallOutcome::Unknown)
        ->and($exception->mayHaveCreatedShipment())->toBe($method->createsShipment());
})->with('a shipment-creating and another operation');

it('classifies a SOAP Fault response by its faultcode', function (string $body, string $errorCode, PlcCallOutcome $outcome, ServiceMethods $method): void {
    $exception = outcomeOf(ScriptedPlcSoapClient::responding($body), $method);

    expect($exception->errorCode)->toBe($errorCode)
        ->and($exception->errorMessage)->toBe('Der Vorgang konnte nicht ausgeführt werden.')
        ->and($exception->response)->toBeNull()
        ->and($exception->outcome)->toBe($outcome)
        ->and($exception->mayHaveCreatedShipment())->toBe($outcome === PlcCallOutcome::Unknown && $method->createsShipment());
})->with([
    'Server' => [soapFaultEnvelope('s:Server'), 's:Server', PlcCallOutcome::Unknown],
    'WCF InternalServiceFault' => [soapFaultEnvelope('a:InternalServiceFault', ' xmlns:a="http://schemas.microsoft.com/net/2005/12/windowscommunicationfoundation/dispatcher"'), 'a:InternalServiceFault', PlcCallOutcome::Unknown],
])->with('a shipment-creating and another operation');

it('classifies a SOAP Client fault as rejected only for read-only operations', function (string $faultCode, ServiceMethods $method): void {
    $exception = outcomeOf(ScriptedPlcSoapClient::responding(soapFaultEnvelope($faultCode)), $method);

    expect($exception->errorCode)->toBe($faultCode)
        ->and($exception->outcome)->toBe(in_array($method->value, READ_ONLY_OPERATIONS, true) ? PlcCallOutcome::Rejected : PlcCallOutcome::Unknown)
        ->and($exception->mayHaveCreatedShipment())->toBe($method->createsShipment());
})->with([
    'Client' => ['s:Client'],
    'Client subcode' => ['s:Client.Authentication'],
])->with(operations());

it('classifies a fault of WCF\'s dispatcher as rejected for every operation', function (ServiceMethods $method, string $localName): void {
    $exception = outcomeOf(ScriptedPlcSoapClient::responding(soapFaultEnvelope('a:'.$localName, ' xmlns:a="'.WCF_DISPATCHER.'"')), $method);

    expect($exception->outcome)->toBe(PlcCallOutcome::Rejected)
        ->and($exception->mayHaveCreatedShipment())->toBeFalse();
})->with(operations())->with(['DeserializationFailed', 'ActionNotSupported', 'InvalidMessage']);

it('classifies a fault of WCF\'s dispatcher by the namespace and local name of its faultcode', function (string $body, string $errorCode, PlcCallOutcome $outcome, ServiceMethods $method): void {
    $exception = outcomeOf(ScriptedPlcSoapClient::responding($body), $method);

    expect($exception->errorCode)->toBe($errorCode)
        ->and($exception->outcome)->toBe($outcome)
        ->and($exception->mayHaveCreatedShipment())->toBe($outcome === PlcCallOutcome::Unknown && $method->createsShipment());
})->with([
    // The message never reached the operation.
    'another prefix' => [soapFaultEnvelope('wcf:DeserializationFailed', ' xmlns:wcf="'.WCF_DISPATCHER.'"'), 'wcf:DeserializationFailed', PlcCallOutcome::Rejected],
    'prefix declared on the envelope' => [
        '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:d="'.WCF_DISPATCHER.'"><s:Body><s:Fault><faultcode>d:InvalidMessage</faultcode><faultstring xml:lang="de-AT">Der Vorgang konnte nicht ausgeführt werden.</faultstring></s:Fault></s:Body></s:Envelope>',
        'd:InvalidMessage',
        PlcCallOutcome::Rejected,
    ],
    // The operation ran, or the code is not the dispatcher's.
    'InternalServiceFault' => [soapFaultEnvelope('a:InternalServiceFault', ' xmlns:a="'.WCF_DISPATCHER.'"'), 'a:InternalServiceFault', PlcCallOutcome::Unknown],
    'DeserializationFailed in another namespace' => [soapFaultEnvelope('a:DeserializationFailed', ' xmlns:a="http://example.com/faults"'), 'a:DeserializationFailed', PlcCallOutcome::Unknown],
    'the dispatcher namespace as another prefix\'s, not the faultcode\'s' => [soapFaultEnvelope('a:DeserializationFailed', ' xmlns:a="http://example.com/faults" xmlns:b="'.WCF_DISPATCHER.'"'), 'a:DeserializationFailed', PlcCallOutcome::Unknown],
    'an undeclared prefix' => [soapFaultEnvelope('a:DeserializationFailed'), 'a:DeserializationFailed', PlcCallOutcome::Unknown],
    'no prefix' => [soapFaultEnvelope('DeserializationFailed'), 'DeserializationFailed', PlcCallOutcome::Unknown],
    'another local name in the dispatcher namespace' => [soapFaultEnvelope('a:DeserializationFailedSoon', ' xmlns:a="'.WCF_DISPATCHER.'"'), 'a:DeserializationFailedSoon', PlcCallOutcome::Unknown],
])->with('a shipment-creating and another operation');

it('reports an undecodable response to an operation that creates no shipment as unknown', function (string $body): void {
    $exception = outcomeOf(ScriptedPlcSoapClient::responding($body), ServiceMethods::PerformEndOfDay, trace: true);

    expect($exception->outcome)->toBe(PlcCallOutcome::Unknown)
        ->and($exception->mayHaveCreatedShipment())->toBeFalse()
        ->and($exception->responseXml)->toBe($body);
})->with([
    'html' => ['<html><body>Service Unavailable</body></html>'],
    'truncated' => [substr(CapturingSoapClient::envelope('<PerformEndOfDayResponse xmlns="http://post.ondot.at"><PerformEndOfDayResult>JVBERi0xLjQK</PerformEndOfDayResult></PerformEndOfDayResponse>'), 0, 120)],
]);

it('reports an empty body to a shipment-creating call as a shipment that may exist', function (ServiceMethods $method, bool $trace): void {
    $client = ScriptedPlcSoapClient::responding('');

    $exception = expectPlcResponseException(fn () => (new SoapPlcTransport(new RecordingSoapClientFactory($client), trace: $trace))->call(TEST_LOCATION, $method, []));

    expect($client->sent)->toHaveCount(1)
        ->and($exception->method)->toBe($method)
        ->and($exception->trackingCodes)->toBe([])
        ->and($exception->response->result)->toBeNull()
        ->and($exception->response->responseXml)->toBe('')
        ->and($exception->response->requestXml)->toBe($trace ? $client->sent[0] : null)
        ->and($exception->getPrevious())->toBeInstanceOf(UnexpectedValueException::class)
        ->and($exception->getMessage())->toBe("PLC responded to {$method->value}, but the response could not be decoded (UnexpectedValueException). The shipment may exist: look it up in PLC before resending it. Tracking codes: none found. The response was empty.");
})->with(operations(static fn (ServiceMethods $method): bool => $method->createsShipment()))->with(['tracing' => true, 'not tracing' => false]);

/**
 * The child elements of an operation's response element, in schema order, as the bundled schema defines them.
 *
 * @return list<string>
 */
function responseElementChildren(ServiceMethods $method): array
{
    $document = new DOMDocument;
    $document->load(CapturingSoapClient::wsdlDirectory().'/ShippingService.xsd0.xsd');

    $xpath = new DOMXPath($document);
    $xpath->registerNamespace('xs', 'http://www.w3.org/2001/XMLSchema');

    $names = [];

    foreach ($xpath->query(sprintf('/xs:schema/xs:element[@name="%sResponse"]/xs:complexType/xs:sequence/xs:element/@name', $method->value)) ?: [] as $attribute) {
        $names[] = (string) $attribute->nodeValue;
    }

    return $names;
}

it('decodes an empty response element, and one with only nil elements, to a value', function (ServiceMethods $method, string $kind): void {
    $children = responseElementChildren($method);
    $content = $kind === 'empty' ? '' : implode('', array_map(
        static fn (string $name): string => sprintf('<%s i:nil="true" xmlns:i="http://www.w3.org/2001/XMLSchema-instance"/>', $name),
        $children,
    ));
    $body = CapturingSoapClient::envelope(sprintf('<%1$sResponse xmlns="http://post.ondot.at">%2$s</%1$sResponse>', $method->value, $content));

    $response = (new SoapPlcTransport(new RecordingSoapClientFactory(ScriptedPlcSoapClient::responding($body))))
        ->call(TEST_LOCATION, $method, []);

    expect($children)->not->toBeEmpty()
        ->and($response->result)->not->toBeNull();
})->with(operations())->with(['empty response element' => 'empty', 'only nil elements' => 'nil']);

it('reports an empty body to an operation that creates no shipment as unknown', function (ServiceMethods $method, bool $trace): void {
    $client = ScriptedPlcSoapClient::responding('');

    $exception = expectPlcRequestException(fn () => (new SoapPlcTransport(new RecordingSoapClientFactory($client), trace: $trace))->call(TEST_LOCATION, $method, []));

    expect($client->sent)->toHaveCount(1)
        ->and($exception->method)->toBe($method)
        ->and($exception->outcome)->toBe(PlcCallOutcome::Unknown)
        ->and($exception->mayHaveCreatedShipment())->toBeFalse()
        ->and($exception->errorCode)->toBe(PlcRequestException::EMPTY_RESPONSE)
        ->and(PlcRequestException::EMPTY_RESPONSE)->toBe('EmptyResponse')
        ->and($exception->response)->toBeInstanceOf(PlcResponse::class)
        ->and($exception->response?->result)->toBeNull()
        ->and($exception->response?->responseXml)->toBe('')
        ->and($exception->response?->requestXml)->toBe($trace ? $client->sent[0] : null)
        ->and($exception->requestXml)->toBe($trace ? $client->sent[0] : null)
        ->and($exception->responseXml)->toBe($trace ? '' : null)
        ->and($exception->getPrevious())->toBeInstanceOf(UnexpectedValueException::class)
        ->and($exception->getMessage())->toBe("{$method->value} failed [EmptyResponse]: PLC responded with an empty body. ".(in_array($method->value, READ_ONLY_OPERATIONS, true)
            ? 'The request only reads from PLC and can be resent.'
            : 'PLC may have carried out the request: look it up in PLC before resending it.'));
})->with(operations(static fn (ServiceMethods $method): bool => ! $method->createsShipment()))->with(['tracing' => true, 'not tracing' => false]);

it('reports an empty response to a shipment-creating call as a shipment that may exist', function (string $entry, ServiceMethods $method, string $body, bool $decoded): void {
    $soap = PlcSoapFake::install()->respondWith($body);

    $exception = expectPlcResponseException(ShipmentFixtures::entryPointCall($entry));

    expect($soap->requests)->toHaveCount(1)
        ->and($exception->method)->toBe($method)
        ->and($exception->trackingCodes)->toBe([])
        ->and($exception->getMessage())->not->toContain('The shipment exists');

    if ($decoded) {
        expect($exception->response->result)->not->toBeNull()
            ->and($exception->getPrevious())->toBeNull()
            ->and($exception->getMessage())->toBe("PLC responded to {$method->value} without a tracking code. The shipment may exist: look it up in PLC before resending it. \$exception->response->result holds the decoded response.");
    } else {
        expect($exception->response->result)->toBeNull()
            ->and($exception->response->responseXml)->toBe('')
            ->and($exception->getPrevious())->toBeInstanceOf(UnexpectedValueException::class)
            ->and($exception->getMessage())->toContain("PLC responded to {$method->value}, but the response could not be decoded")
            ->and($exception->getMessage())->toContain('The shipment may exist: look it up in PLC before resending it. Tracking codes: none found.');
    }
})->with([
    'adapter, empty body' => ['adapter', ServiceMethods::ImportShipment, '', false],
    'adapter, empty response element' => ['adapter', ServiceMethods::ImportShipment, CapturingSoapClient::envelope('<ImportShipmentResponse xmlns="http://post.ondot.at"/>'), true],
    'adapter, parcels without codes' => ['adapter', ServiceMethods::ImportShipment, CapturingSoapClient::envelope('<ImportShipmentResponse xmlns="http://post.ondot.at"><ImportShipmentResult><ColloRow><ColloCodeList/></ColloRow></ImportShipmentResult><pdfData>JVBERi0xLjQK</pdfData></ImportShipmentResponse>'), true],
    'createLabel(), empty body' => ['createLabel()', ServiceMethods::ImportShipment, '', false],
    'createLabel(), empty response element' => ['createLabel()', ServiceMethods::ImportShipment, CapturingSoapClient::envelope('<ImportShipmentResponse xmlns="http://post.ondot.at"/>'), true],
    'createLabel(), parcels without codes' => ['createLabel()', ServiceMethods::ImportShipment, CapturingSoapClient::envelope('<ImportShipmentResponse xmlns="http://post.ondot.at"><ImportShipmentResult><ColloRow><ColloCodeList><ColloCodeRow><Code> </Code><NumberTypeID>213</NumberTypeID></ColloCodeRow></ColloCodeList></ColloRow></ImportShipmentResult></ImportShipmentResponse>'), true],
    'createQr(), empty body' => ['createQr()', ServiceMethods::ImportShipmentAndGenerateBarcode, '', false],
    'createQr(), empty response element' => ['createQr()', ServiceMethods::ImportShipmentAndGenerateBarcode, CapturingSoapClient::envelope('<ImportShipmentAndGenerateBarcodeResponse xmlns="http://post.ondot.at"/>'), true],
    'request(), empty body' => ['request()', ServiceMethods::ImportShipment, '', false],
]);

it('reports a fault raised before sending as not sent', function (): void {
    // SoapClient refuses to encode a string that is not UTF-8, before sending.
    $client = ScriptedPlcSoapClient::responding('');
    $exception = outcomeOf($client, ServiceMethods::ImportShipment, payload: INVALID_UTF8_SHIPMENT);

    expect($client->sent)->toBe([])
        ->and($exception->outcome)->toBe(PlcCallOutcome::NotSent)
        ->and($exception->mayHaveCreatedShipment())->toBeFalse()
        ->and($exception->errorMessage)->toContain('is not a valid utf-8 string');
});

it('reports a fault raised while loading the WSDL as not sent', function (): void {
    $factory = Mockery::mock(SoapClientFactory::class);
    $factory->shouldReceive('make')->once()->andThrow(new SoapFault('WSDL', 'SOAP-ERROR: Parsing WSDL: Couldn\'t load'));

    expect(fn () => (new SoapPlcTransport($factory))->call(TEST_LOCATION, ServiceMethods::ImportShipment, []))->toThrow(
        fn (PlcRequestException $exception) => expect($exception->outcome)->toBe(PlcCallOutcome::NotSent)
            ->and($exception->mayHaveCreatedShipment())->toBeFalse(),
    );
});

it('treats every fault of a client that does not record its stage as unknown', function (): void {
    $exception = outcomeOf(new ScriptedSoapClient(static fn (): never => throw new SoapFault('HTTP', 'Could not connect to host')), ServiceMethods::ImportShipment);

    expect($exception->outcome)->toBe(PlcCallOutcome::Unknown)
        ->and($exception->mayHaveCreatedShipment())->toBeTrue();
});

it('never attaches the XML of the previous call to a fault raised before sending', function (): void {
    $client = ScriptedPlcSoapClient::responding(CapturingSoapClient::envelope('<PerformEndOfDayResponse xmlns="http://post.ondot.at"><PerformEndOfDayResult>JVBERi0xLjQK</PerformEndOfDayResult></PerformEndOfDayResponse>'));
    $transport = new SoapPlcTransport(new RecordingSoapClientFactory($client), trace: true);

    $response = $transport->call(TEST_LOCATION, ServiceMethods::PerformEndOfDay, []);

    $exception = expectPlcRequestException(fn () => $transport->call(TEST_LOCATION, ServiceMethods::ImportShipment, INVALID_UTF8_SHIPMENT));

    expect($response->requestXml)->not->toBeNull()
        ->and($response->responseXml)->not->toBeNull()
        ->and($exception->outcome)->toBe(PlcCallOutcome::NotSent)
        ->and($exception->requestXml)->toBeNull()
        ->and($exception->responseXml)->toBeNull();
});

it('attaches the request of a call the HTTP layer failed, when tracing', function (bool $trace): void {
    $client = ScriptedPlcSoapClient::failingWith('Error Fetching http headers');
    $exception = outcomeOf($client, ServiceMethods::ImportShipment, $trace);

    expect($exception->requestXml)->toBe($trace ? $client->sent[0] : null)
        ->and($exception->responseXml)->toBeNull();
})->with(['tracing' => true, 'not tracing' => false]);

it('keeps the raw response only until a call decodes it', function (): void {
    $client = ScriptedPlcSoapClient::responding(CapturingSoapClient::envelope('<PerformEndOfDayResponse xmlns="http://post.ondot.at"><PerformEndOfDayResult>JVBERi0xLjQK</PerformEndOfDayResult></PerformEndOfDayResponse>'));
    $response = (new SoapPlcTransport(new RecordingSoapClientFactory($client), trace: true))->call(TEST_LOCATION, ServiceMethods::PerformEndOfDay, []);

    expect($response->result)->not->toBeNull()
        ->and($response->responseXml)->toContain('JVBERi0xLjQK')
        ->and($client->rawResponse())->toBeNull();
});
