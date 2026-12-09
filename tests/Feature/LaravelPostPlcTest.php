<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Configuration\PlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ImportShipmentAndGenerateBarcodeResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ImportShipmentResult;
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\InvalidPlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcRequestException;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcResponseException;
use AlexanderPoellmann\LaravelPostPlc\LaravelPostPlc;
use AlexanderPoellmann\LaravelPostPlc\Testing\FakePlcTransport;
use AlexanderPoellmann\LaravelPostPlc\Transport\PlcResponse;
use Illuminate\Contracts\Support\Arrayable;
use Spatie\LaravelData\Exceptions\CannotCreateData;

it('hydrates the response DTO for a successful import', function (ServiceMethods $method, string $dataClass): void {
    $client = new LaravelPostPlc(transport: new FakePlcTransport(['pdfData' => 'label-data']));
    $client->request($method, []);

    $result = $client->toObject();

    expect($result)->toBeInstanceOf($dataClass)
        ->and($result->pdfData)->toBe('label-data');
})->with([
    'shipment' => [ServiceMethods::ImportShipment, ImportShipmentResult::class],
    'barcode' => [ServiceMethods::ImportShipmentAndGenerateBarcode, ImportShipmentAndGenerateBarcodeResult::class],
]);

it('clears the previous response when a subsequent SOAP call fails', function (): void {
    $transport = (new FakePlcTransport)->sequence(
        ['pdfData' => 'old-label'],
        new PlcRequestException(ServiceMethods::ImportShipmentAndGenerateBarcode, 'Server', 'Unavailable'),
    );
    $client = new LaravelPostPlc(transport: $transport);

    $client->request(ServiceMethods::ImportShipment, []);

    expect(fn () => $client->request(ServiceMethods::ImportShipmentAndGenerateBarcode, []))->toThrow(PlcRequestException::class, 'Unavailable');
    expect($client->getResponse())->toBeNull()
        ->and($client->toArray())->toBe([])
        ->and($client->lastMethod())->toBe(ServiceMethods::ImportShipmentAndGenerateBarcode)
        ->and(fn () => $client->toObject())->toThrow(LogicException::class);
});

it('uses the selected endpoint and preserves false and zero in SOAP payloads', function (bool $sandbox, string $endpoint): void {
    $transport = new FakePlcTransport(['ok' => true]);
    $client = new LaravelPostPlc(new PlcConfiguration(
        identifier: 'test',
        clientId: '1',
        orgUnitId: '2',
        orgUnitGuid: 'guid',
        sandbox: $sandbox,
        productionEndpoint: 'https://production.invalid',
        sandboxEndpoint: 'https://sandbox.invalid',
    ), $transport);

    $response = $client->request(ServiceMethods::ImportShipment, [
        'CustomDataBit1' => false,
        'ReturnDays' => 0,
        'OmitMe' => null,
    ], asRow: true);

    expect($response)->toBeInstanceOf(PlcResponse::class)
        ->and($response)->toBe($client->getResponse())
        ->and($response->method)->toBe(ServiceMethods::ImportShipment)
        ->and($response->location)->toBe($endpoint)
        ->and($client->toArray())->toBe(['ok' => true])
        ->and($transport->calls)->toHaveCount(1)
        ->and($transport->calls[0]['location'])->toBe($endpoint)
        ->and($transport->calls[0]['method'])->toBe(ServiceMethods::ImportShipment)
        ->and($transport->calls[0]['payload'])->toBe([
            'row' => [
                'CustomDataBit1' => false,
                'ReturnDays' => 0,
            ],
        ]);
})->with([
    'sandbox' => [true, 'https://sandbox.invalid'],
    'production' => [false, 'https://production.invalid'],
]);

/** An ImportShipment response whose second collo code has no NumberTypeID, so ColloCode cannot be created. */
function brokenShipmentResponse(string $method = 'ImportShipment'): array
{
    return [
        $method.'Result' => (object) ['ColloRow' => [
            (object) ['ColloCodeList' => (object) ['ColloCodeRow' => [
                (object) ['Code' => '1000000000000000000051', 'NumberTypeID' => 213],
                (object) ['Code' => 'CC000000051AT'],
            ]]],
            (object) ['ColloCodeList' => (object) ['ColloCodeRow' => [
                (object) ['Code' => '1000000000000000000052', 'NumberTypeID' => 213],
            ]]],
        ]],
        'pdfData' => 'JVBERi0xLjQK',
        'zplLabelData' => '^XA^FDMuster^FS^XZ',
    ];
}

it('keeps the response of a created shipment when toObject() cannot hydrate it', function (ServiceMethods $method): void {
    $client = new LaravelPostPlc(transport: new FakePlcTransport(brokenShipmentResponse($method->value)));
    $client->request($method, []);

    try {
        $client->toObject();
        test()->fail('Expected a PlcResponseException.');
    } catch (PlcResponseException $exception) {
        expect($exception->method)->toBe($method)
            ->and($exception->trackingCodes)->toBe(['1000000000000000000051', 'CC000000051AT', '1000000000000000000052'])
            ->and($exception->response)->toBe($client->getResponse())
            ->and($exception->response->result['pdfData'])->toBe('JVBERi0xLjQK')
            ->and($exception->response->result['zplLabelData'])->toBe('^XA^FDMuster^FS^XZ')
            ->and($exception->getPrevious())->not->toBeNull()
            ->and($exception->getMessage())->toContain('1000000000000000000051, CC000000051AT, 1000000000000000000052')
            ->and($exception->getMessage())->toContain('$exception->response')
            ->and($exception->getMessage())->not->toContain('JVBERi0xLjQK')
            ->and($exception->getMessage())->not->toContain('^XA');
    }
})->with([
    ServiceMethods::ImportShipment,
    ServiceMethods::ImportShipmentAndGenerateBarcode,
    ServiceMethods::ImportShipmentReturnImage,
    ServiceMethods::ImportShipmentForce,
]);

it('keeps the response of a completed groupage shipment when it cannot be hydrated', function (): void {
    $client = new LaravelPostPlc(transport: new FakePlcTransport([
        'CompleteGroupageShipmentResult' => (object) [
            'ColloCodeList' => (object) ['ColloCodeRow' => [(object) ['Code' => 'PALLET-0001']]],
        ],
        'labelData' => 'JVBERi0xLjQK',
    ]));
    $client->request(ServiceMethods::CompleteGroupageShipment, []);

    expect(fn () => $client->toObject())->toThrow(
        fn (PlcResponseException $exception) => expect($exception->trackingCodes)->toBe(['PALLET-0001'])
            ->and($exception->response->result['labelData'])->toBe('JVBERi0xLjQK'),
    );
});

it('guards toData() for shipment-creating operations only', function (): void {
    $client = new LaravelPostPlc(transport: (new FakePlcTransport)->using(
        static fn (ServiceMethods $method): array => brokenShipmentResponse(),
    ));

    $client->request(ServiceMethods::ImportShipment, []);
    expect(fn () => $client->toData(ImportShipmentResult::class))->toThrow(PlcResponseException::class);

    $client->request(ServiceMethods::CancelShipments, []);
    expect(fn () => $client->toData(ImportShipmentResult::class))->toThrow(CannotCreateData::class);
});

it('guards toArray() and toCollection() for shipment-creating operations only', function (): void {
    $unreadable = new class implements Arrayable
    {
        public function toArray(): array
        {
            throw new RuntimeException('cannot normalise');
        }
    };
    $client = new LaravelPostPlc(transport: new FakePlcTransport($unreadable));

    $client->request(ServiceMethods::ImportShipment, []);
    expect(fn () => $client->toArray())->toThrow(
        fn (PlcResponseException $exception) => expect($exception->response)->toBe($client->getResponse())
            ->and($exception->getPrevious()?->getMessage())->toBe('cannot normalise'),
    )
        ->and(fn () => $client->toCollection())->toThrow(PlcResponseException::class);

    $client->request(ServiceMethods::CancelShipments, []);
    expect(fn () => $client->toArray())->toThrow(RuntimeException::class, 'cannot normalise');
});

it('rejects an endpoint that is not a service address when the configuration loads', function (string $key, string $value, string $message): void {
    config()->set($key, $value);

    expect(fn () => PlcConfiguration::fromConfig())->toThrow(InvalidPlcConfiguration::class, $message);
})->with([
    'production WSDL' => ['post-plc.endpoints.production', 'https://plc.post.at/Post.Webservice/ShippingService.svc?wsdl', '"https://plc.post.at/Post.Webservice/ShippingService.svc?wsdl" is a WSDL address'],
    'sandbox WSDL' => ['post-plc.endpoints.sandbox', 'https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc?WSDL', 'is a WSDL address'],
    'single WSDL' => ['post-plc.endpoints.production', 'https://plc.post.at/Post.Webservice/ShippingService.svc?singleWsdl', 'is a WSDL address'],
    'WSDL part' => ['post-plc.endpoints.production', 'https://plc.post.at/Post.Webservice/ShippingService.svc?wsdl=wsdl0', 'is a WSDL address'],
    'XSD' => ['post-plc.endpoints.sandbox', 'https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc?xsd=xsd0', 'is a WSDL address'],
    'empty' => ['post-plc.endpoints.sandbox', '', 'The PLC sandbox endpoint "" is not a service address. post-plc.endpoints.sandbox (PLC_SANDBOX_ENDPOINT)'],
    'blank' => ['post-plc.endpoints.production', '   ', 'The PLC production endpoint "   " is not a service address. post-plc.endpoints.production (PLC_ENDPOINT)'],
    'no scheme' => ['post-plc.endpoints.production', 'plc.post.at/Post.Webservice/ShippingService.svc/secure', 'is not a service address'],
    'other scheme' => ['post-plc.endpoints.production', 'ftp://plc.post.at/Post.Webservice/ShippingService.svc/secure', 'is not a service address'],
    'no host' => ['post-plc.endpoints.sandbox', 'https:///DataService/Post.Webservice/ShippingService.svc/secure', 'is not a service address'],
]);

it('accepts a service address without /secure, for example behind a proxy', function (): void {
    config()->set('post-plc.endpoints.sandbox', 'http://plc-proxy.example.com:8080/ShippingService.svc');

    expect(PlcConfiguration::fromConfig()->endpoint())->toBe('http://plc-proxy.example.com:8080/ShippingService.svc');
});

it('rejects a profile endpoint that is a WSDL address', function (): void {
    config()->set('post-plc.profiles.store-b', ['endpoints' => ['production' => 'https://plc.post.at/Post.Webservice/ShippingService.svc?wsdl']]);

    expect(fn () => PlcConfiguration::fromConfig('store-b'))->toThrow(
        InvalidPlcConfiguration::class,
        'The PLC production endpoint "https://plc.post.at/Post.Webservice/ShippingService.svc?wsdl" is a WSDL address. post-plc.endpoints.production (PLC_ENDPOINT) and a profile\'s endpoints.production expect the service address, such as https://plc.post.at/Post.Webservice/ShippingService.svc/secure.',
    );
});

it('sends requests to the service addresses by default', function (): void {
    $configuration = PlcConfiguration::fromConfig();

    expect(config('post-plc.endpoints'))->toBe([
        'production' => 'https://plc.post.at/Post.Webservice/ShippingService.svc/secure',
        'sandbox' => 'https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc/secure',
    ])
        ->and($configuration->endpoint())->toBe('https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc/secure')
        ->and($configuration->productionEndpoint)->toBe('https://plc.post.at/Post.Webservice/ShippingService.svc/secure');
});
