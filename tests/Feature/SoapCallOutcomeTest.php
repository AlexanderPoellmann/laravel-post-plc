<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Contracts\SoapClientFactory;
use AlexanderPoellmann\LaravelPostPlc\Enums\PlcCallOutcome;
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcRequestException;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\CapturingSoapClient;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\RecordingSoapClientFactory;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\ScriptedPlcSoapClient;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\ScriptedSoapClient;
use AlexanderPoellmann\LaravelPostPlc\Transport\SoapPlcTransport;

const OUTCOME_TEST_LOCATION = 'https://plc.example.com/Post.Webservice/ShippingService.svc/secure';

const WCF_DISPATCHER = 'http://schemas.microsoft.com/net/2005/12/windowscommunicationfoundation/dispatcher';

/** A shipment SoapClient cannot encode: its number is not UTF-8. */
const INVALID_UTF8_SHIPMENT = ['row' => ['Number' => "SHIPMENT-\xFF"]];

/** @param  array<string, mixed>|null  $payload */
function outcomeOf(SoapClient $client, ServiceMethods $method, bool $trace = false, ?array $payload = null): PlcRequestException
{
    $payload ??= $method === ServiceMethods::ImportShipment ? ['row' => []] : [];

    try {
        (new SoapPlcTransport(new RecordingSoapClientFactory($client), trace: $trace))->call(OUTCOME_TEST_LOCATION, $method, $payload);
    } catch (PlcRequestException $exception) {
        return $exception;
    }

    throw new LogicException('Expected a PlcRequestException.');
}

function soapFaultEnvelope(string $faultCode, string $namespaces = ''): string
{
    return CapturingSoapClient::envelope(sprintf(
        '<s:Fault><faultcode%s>%s</faultcode><faultstring xml:lang="de-AT">Der Vorgang konnte nicht ausgeführt werden.</faultstring></s:Fault>',
        $namespaces,
        $faultCode,
    ));
}

dataset('operations', [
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
])->with('operations');

it('classifies an HTTP error status without a SOAP answer by the status line', function (string $statusLine, PlcCallOutcome $outcome, ServiceMethods $method): void {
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
])->with('operations');

it('treats an HTTP error as unknown when the status line cannot be found', function (?string $headers): void {
    $exception = outcomeOf(ScriptedPlcSoapClient::failingWith('Forbidden', $headers), ServiceMethods::ImportShipment);

    expect($exception->outcome)->toBe(PlcCallOutcome::Unknown)
        ->and($exception->mayHaveCreatedShipment())->toBeTrue();
})->with([
    'no headers' => [null],
    // The headers of an earlier answer carry another reason phrase.
    'headers of an earlier call' => ["HTTP/1.1 200 OK\r\nContent-Type: text/xml"],
    'no status line' => ['Content-Type: text/html'],
]);

it('treats an HTTP layer that returns no answer and no fault as unknown', function (ServiceMethods $method): void {
    $exception = outcomeOf(new ScriptedPlcSoapClient(static fn (): ?string => null), $method);

    expect($exception->errorCode)->toBe('Client')
        ->and($exception->errorMessage)->toBe('SoapClient::__doRequest() returned non string value')
        ->and($exception->outcome)->toBe(PlcCallOutcome::Unknown)
        ->and($exception->mayHaveCreatedShipment())->toBe($method->createsShipment());
})->with('operations');

it('classifies a SOAP Fault answer by its faultcode', function (string $body, string $errorCode, PlcCallOutcome $outcome, ServiceMethods $method): void {
    $exception = outcomeOf(ScriptedPlcSoapClient::answering($body), $method);

    expect($exception->errorCode)->toBe($errorCode)
        ->and($exception->errorMessage)->toBe('Der Vorgang konnte nicht ausgeführt werden.')
        ->and($exception->response)->toBeNull()
        ->and($exception->outcome)->toBe($outcome)
        ->and($exception->mayHaveCreatedShipment())->toBe($outcome === PlcCallOutcome::Unknown && $method->createsShipment());
})->with([
    'Client' => [soapFaultEnvelope('s:Client'), 's:Client', PlcCallOutcome::Rejected],
    'Client subcode' => [soapFaultEnvelope('s:Client.Authentication'), 's:Client.Authentication', PlcCallOutcome::Rejected],
    'Server' => [soapFaultEnvelope('s:Server'), 's:Server', PlcCallOutcome::Unknown],
    'WCF InternalServiceFault' => [soapFaultEnvelope('a:InternalServiceFault', ' xmlns:a="http://schemas.microsoft.com/net/2005/12/windowscommunicationfoundation/dispatcher"'), 'a:InternalServiceFault', PlcCallOutcome::Unknown],
])->with('operations');

it('classifies a fault of WCF\'s dispatcher by the namespace and local name of its faultcode', function (string $body, string $errorCode, PlcCallOutcome $outcome, ServiceMethods $method): void {
    $exception = outcomeOf(ScriptedPlcSoapClient::answering($body), $method);

    expect($exception->errorCode)->toBe($errorCode)
        ->and($exception->outcome)->toBe($outcome)
        ->and($exception->mayHaveCreatedShipment())->toBe($outcome === PlcCallOutcome::Unknown && $method->createsShipment());
})->with([
    // The message never reached the operation.
    'DeserializationFailed' => [soapFaultEnvelope('a:DeserializationFailed', ' xmlns:a="'.WCF_DISPATCHER.'"'), 'a:DeserializationFailed', PlcCallOutcome::Rejected],
    'ActionNotSupported' => [soapFaultEnvelope('a:ActionNotSupported', ' xmlns:a="'.WCF_DISPATCHER.'"'), 'a:ActionNotSupported', PlcCallOutcome::Rejected],
    'InvalidMessage' => [soapFaultEnvelope('a:InvalidMessage', ' xmlns:a="'.WCF_DISPATCHER.'"'), 'a:InvalidMessage', PlcCallOutcome::Rejected],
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
])->with('operations');

it('reports an undecodable answer to an operation that creates no shipment as unknown', function (string $body): void {
    $exception = outcomeOf(ScriptedPlcSoapClient::answering($body), ServiceMethods::PerformEndOfDay, trace: true);

    expect($exception->outcome)->toBe(PlcCallOutcome::Unknown)
        ->and($exception->mayHaveCreatedShipment())->toBeFalse()
        ->and($exception->responseXml)->toBe($body);
})->with([
    'html' => ['<html><body>Service Unavailable</body></html>'],
    'truncated' => [substr(CapturingSoapClient::envelope('<PerformEndOfDayResponse xmlns="http://post.ondot.at"><PerformEndOfDayResult>JVBERi0xLjQK</PerformEndOfDayResult></PerformEndOfDayResponse>'), 0, 120)],
]);

it('reports a fault raised before sending as not sent', function (): void {
    // SoapClient refuses to encode a string that is not UTF-8, before sending.
    $client = ScriptedPlcSoapClient::answering('');
    $exception = outcomeOf($client, ServiceMethods::ImportShipment, payload: INVALID_UTF8_SHIPMENT);

    expect($client->sent)->toBe([])
        ->and($exception->outcome)->toBe(PlcCallOutcome::NotSent)
        ->and($exception->mayHaveCreatedShipment())->toBeFalse()
        ->and($exception->errorMessage)->toContain('is not a valid utf-8 string');
});

it('reports a fault raised while loading the WSDL as not sent', function (): void {
    $factory = Mockery::mock(SoapClientFactory::class);
    $factory->shouldReceive('make')->once()->andThrow(new SoapFault('WSDL', 'SOAP-ERROR: Parsing WSDL: Couldn\'t load'));

    expect(fn () => (new SoapPlcTransport($factory))->call(OUTCOME_TEST_LOCATION, ServiceMethods::ImportShipment, []))->toThrow(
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
    $client = ScriptedPlcSoapClient::answering(CapturingSoapClient::envelope('<PerformEndOfDayResponse xmlns="http://post.ondot.at"><PerformEndOfDayResult>JVBERi0xLjQK</PerformEndOfDayResult></PerformEndOfDayResponse>'));
    $transport = new SoapPlcTransport(new RecordingSoapClientFactory($client), trace: true);

    $response = $transport->call(OUTCOME_TEST_LOCATION, ServiceMethods::PerformEndOfDay, []);

    try {
        $transport->call(OUTCOME_TEST_LOCATION, ServiceMethods::ImportShipment, INVALID_UTF8_SHIPMENT);
        test()->fail('Expected a PlcRequestException.');
    } catch (PlcRequestException $exception) {
        expect($response->requestXml)->not->toBeNull()
            ->and($response->responseXml)->not->toBeNull()
            ->and($exception->outcome)->toBe(PlcCallOutcome::NotSent)
            ->and($exception->requestXml)->toBeNull()
            ->and($exception->responseXml)->toBeNull();
    }
});

it('attaches the request of a call the HTTP layer failed, when tracing', function (bool $trace): void {
    $client = ScriptedPlcSoapClient::failingWith('Error Fetching http headers');
    $exception = outcomeOf($client, ServiceMethods::ImportShipment, $trace);

    expect($exception->requestXml)->toBe($trace ? $client->sent[0] : null)
        ->and($exception->responseXml)->toBeNull();
})->with(['tracing' => true, 'not tracing' => false]);

it('keeps the constructor default of an errorCode answer as rejected', function (): void {
    $exception = new PlcRequestException(ServiceMethods::ImportShipment, 'SN#10005', 'Ungültige KundenID');

    expect($exception->outcome)->toBe(PlcCallOutcome::Rejected)
        ->and($exception->mayHaveCreatedShipment())->toBeFalse()
        ->and((new PlcRequestException(ServiceMethods::ImportShipment, 'HTTP', 'Error Fetching http headers', outcome: PlcCallOutcome::Unknown))->mayHaveCreatedShipment())->toBeTrue()
        ->and((new PlcRequestException(ServiceMethods::CancelShipments, 'HTTP', 'Error Fetching http headers', outcome: PlcCallOutcome::Unknown))->mayHaveCreatedShipment())->toBeFalse();
});
