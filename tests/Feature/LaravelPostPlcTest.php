<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Configuration\PlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Contracts\PlcTransport;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\BuildGroupageShipmentResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\CancelPickupOrderResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\CancelShipmentsResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\CompleteGroupageShipmentResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\GetAllowedServicesForCountryResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\GetAvailableTimeWindowsForPickupOrderResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ImportAddressResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ImportPickupOrderBusinessResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ImportShipmentAndGenerateBarcodeResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ImportShipmentForceResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ImportShipmentResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ImportShipmentReturnImageResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\PerformEndOfDayResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\PerformEndOfDaySelectResult;
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\InvalidPlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcRequestException;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcResponseException;
use AlexanderPoellmann\LaravelPostPlc\Facades\LaravelPostPlc as LaravelPostPlcFacade;
use AlexanderPoellmann\LaravelPostPlc\LaravelPostPlc;
use AlexanderPoellmann\LaravelPostPlc\Testing\FakePlcTransport;
use AlexanderPoellmann\LaravelPostPlc\Transport\PlcResponse;
use Illuminate\Contracts\Support\Arrayable;
use Spatie\LaravelData\Data;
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

it('hydrates the …Result DTO of every PLC operation with toObject()', function (ServiceMethods $method, string $dataClass): void {
    $client = new LaravelPostPlc(transport: new FakePlcTransport(['errorCode' => null]));
    $client->request($method, []);

    expect($client->toObject())->toBeInstanceOf($dataClass);
})->with([
    'ImportShipment' => [ServiceMethods::ImportShipment, ImportShipmentResult::class],
    'ImportShipmentAndGenerateBarcode' => [ServiceMethods::ImportShipmentAndGenerateBarcode, ImportShipmentAndGenerateBarcodeResult::class],
    'ImportShipmentReturnImage' => [ServiceMethods::ImportShipmentReturnImage, ImportShipmentReturnImageResult::class],
    'ImportShipmentForce' => [ServiceMethods::ImportShipmentForce, ImportShipmentForceResult::class],
    'ImportAddress' => [ServiceMethods::ImportAddress, ImportAddressResult::class],
    'PerformEndOfDay' => [ServiceMethods::PerformEndOfDay, PerformEndOfDayResult::class],
    'PerformEndOfDaySelect' => [ServiceMethods::PerformEndOfDaySelect, PerformEndOfDaySelectResult::class],
    'CancelShipments' => [ServiceMethods::CancelShipments, CancelShipmentsResult::class],
    'GetAllowedServicesForCountry' => [ServiceMethods::GetAllowedServicesForCountry, GetAllowedServicesForCountryResult::class],
    'GetAvailableTimeWindowsForPickupOrder' => [ServiceMethods::GetAvailableTimeWindowsForPickupOrder, GetAvailableTimeWindowsForPickupOrderResult::class],
    'ImportPickupOrderBusiness' => [ServiceMethods::ImportPickupOrderBusiness, ImportPickupOrderBusinessResult::class],
    'CancelPickupOrder' => [ServiceMethods::CancelPickupOrder, CancelPickupOrderResult::class],
    'BuildGroupageShipment' => [ServiceMethods::BuildGroupageShipment, BuildGroupageShipmentResult::class],
    'CompleteGroupageShipment' => [ServiceMethods::CompleteGroupageShipment, CompleteGroupageShipmentResult::class],
]);

it('maps every operation of the PLC schema in toObject()', function (): void {
    $operations = ServiceMethods::cases();

    foreach ($operations as $method) {
        $client = new LaravelPostPlc(transport: new FakePlcTransport([]));
        $client->request($method, []);

        expect($client->toObject())->toBeInstanceOf(Data::class)
            ->and($client->toObject()::class)->toBe('AlexanderPoellmann\\LaravelPostPlc\\DataTransferObjects\\'.$method->value.'Result');
    }

    expect($operations)->toHaveCount(14);
});

it('returns errorCode answers from toObject() and toData() without throwing', function (ServiceMethods $method, string $dataClass): void {
    $client = new LaravelPostPlc(transport: new FakePlcTransport(['errorCode' => 'SN#10035', 'errorMessage' => 'Es wurde kein korrektes Produkt gewählt.', 'pdfData' => 'JVBERi0xLjQK']));
    $client->request($method, []);

    expect($client->toObject()->errorCode)->toBe('SN#10035')
        ->and($client->toData($dataClass)->errorCode)->toBe('SN#10035');
})->with([
    'ImportShipmentReturnImage' => [ServiceMethods::ImportShipmentReturnImage, ImportShipmentReturnImageResult::class],
    'ImportShipmentForce' => [ServiceMethods::ImportShipmentForce, ImportShipmentForceResult::class],
    'CompleteGroupageShipment' => [ServiceMethods::CompleteGroupageShipment, CompleteGroupageShipmentResult::class],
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
        orgUnitGuid: '00000000-0000-0000-0000-00000000000a',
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

/** An ImportShipment response whose second collo code has no NumberTypeID, so ColloCodeRow cannot be created. */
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

it('uses Post\'s service address for a blank top-level endpoint, as for an unset one', function (string $blank): void {
    config()->set('post-plc.endpoints.production', $blank);
    config()->set('post-plc.endpoints.sandbox', $blank);

    $configuration = PlcConfiguration::fromConfig();

    expect($configuration->productionEndpoint)->toBe('https://plc.post.at/Post.Webservice/ShippingService.svc/secure')
        ->and($configuration->sandboxEndpoint)->toBe('https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc/secure');
})->with(['empty' => [''], 'blank' => ['   ']]);

it('still rejects an empty endpoint in a configuration built directly', function (): void {
    expect(fn () => new PlcConfiguration(null, '1', '2', '00000000-0000-0000-0000-00000000000a', false, '', PlcConfiguration::SANDBOX_ENDPOINT))
        ->toThrow(InvalidPlcConfiguration::class, 'The PLC production endpoint "" is not a service address. post-plc.endpoints.production (PLC_ENDPOINT)');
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
    'no scheme' => ['post-plc.endpoints.production', 'plc.post.at/Post.Webservice/ShippingService.svc/secure', 'is not a service address'],
    'other scheme' => ['post-plc.endpoints.production', 'ftp://plc.post.at/Post.Webservice/ShippingService.svc/secure', 'is not a service address'],
    'no host' => ['post-plc.endpoints.sandbox', 'https:///DataService/Post.Webservice/ShippingService.svc/secure', 'is not a service address'],
]);

it('accepts a service address without /secure, for example behind a proxy', function (): void {
    config()->set('post-plc.endpoints.sandbox', 'https://plc-proxy.example.com:8443/ShippingService.svc');

    expect(PlcConfiguration::fromConfig()->endpoint())->toBe('https://plc-proxy.example.com:8443/ShippingService.svc');
});

it('requires https for an endpoint, naming the key but not the value', function (string $key, string $value, ?string $profile): void {
    config()->set('post-plc.profiles.store-b', [
        'client_id' => '223456',
        'org_unit_id' => '754321',
        'org_unit_guid' => '00000000-0000-0000-0000-000000000002',
    ]);
    config()->set($key, $value);

    try {
        PlcConfiguration::fromConfig($profile);
        test()->fail('Expected an InvalidPlcConfiguration.');
    } catch (InvalidPlcConfiguration $exception) {
        expect($exception->getMessage())->toBe("The PLC configuration value {$key} must be an https URL. Requests to Post carry credentials and personal data, so plain http is allowed only for localhost, 127.0.0.1 and [::1].")
            ->and($exception->getMessage())->not->toContain('example.com');
    }
})->with([
    'production' => ['post-plc.endpoints.production', 'http://plc-proxy.example.com/ShippingService.svc', null],
    'sandbox' => ['post-plc.endpoints.sandbox', 'HTTP://plc-proxy.example.com:8080/ShippingService.svc', null],
    'credentials in the address' => ['post-plc.endpoints.sandbox', 'http://user:secret@plc-proxy.example.com/ShippingService.svc', null],
    'a host that only starts like a loopback host' => ['post-plc.endpoints.production', 'http://localhost.example.com/ShippingService.svc', null],
    'profile production' => ['post-plc.profiles.store-b.endpoints.production', 'http://store-b.example.com/plc', 'store-b'],
    'profile sandbox' => ['post-plc.profiles.store-b.endpoints.sandbox', 'http://store-b.example.com/plc', 'store-b'],
    // A profile falls back to the top-level endpoint: the error names the key that holds the value.
    'top level, read for a profile' => ['post-plc.endpoints.sandbox', 'http://plc-proxy.example.com/ShippingService.svc', 'store-b'],
]);

it('allows plain http only for a loopback host', function (string $endpoint): void {
    config()->set('post-plc.endpoints.sandbox', $endpoint);

    expect(PlcConfiguration::fromConfig()->endpoint())->toBe($endpoint);
})->with([
    'localhost' => ['http://localhost:8080/ShippingService.svc'],
    'localhost in capitals' => ['http://LOCALHOST/ShippingService.svc'],
    '127.0.0.1' => ['http://127.0.0.1:8080/ShippingService.svc'],
    '[::1]' => ['http://[::1]:8080/ShippingService.svc'],
    'https' => ['https://plc-proxy.example.com/ShippingService.svc'],
]);

it('requires https for the endpoints of a configuration built directly', function (): void {
    expect(fn () => new PlcConfiguration(null, '1', '2', '00000000-0000-0000-0000-00000000000a', false, 'http://plc.example.com/plc', PlcConfiguration::SANDBOX_ENDPOINT, 'direct'))
        ->toThrow(InvalidPlcConfiguration::class, 'The PLC configuration value post-plc.profiles.direct.endpoints.production must be an https URL.');
});

it('sends a faked request without credentials, and records it', function (Closure $call, ServiceMethods $method): void {
    config()->set('post-plc.client_id', '');
    config()->set('post-plc.org_unit_id', null);
    config()->set('post-plc.org_unit_guid', '');
    $transport = LaravelPostPlcFacade::fake(['errorCode' => null]);

    $call(app(LaravelPostPlc::class));

    expect(app(LaravelPostPlc::class)->isConfigured())->toBeFalse();
    $transport->assertSentCount(1);
    $transport->assertSent($method);
})->with([
    'request()' => [static fn (LaravelPostPlc $client): mixed => $client->request(ServiceMethods::CancelShipments, []), ServiceMethods::CancelShipments],
    'call()' => [static fn (LaravelPostPlc $client): mixed => $client->call(ServiceMethods::PerformEndOfDay, []), ServiceMethods::PerformEndOfDay],
]);

it('checks the configuration before a real transport is reached', function (): void {
    config()->set('post-plc.client_id', '');

    // The test case's SoapClientFactory throws a LogicException when the transport is used.
    expect(fn () => app(LaravelPostPlc::class)->request(ServiceMethods::PerformEndOfDay, []))
        ->toThrow(InvalidPlcConfiguration::class);
});

it('checks the configuration before a custom transport is reached', function (string $missing, Closure $call): void {
    config()->set("post-plc.{$missing}", null);
    $transport = new class implements PlcTransport
    {
        public int $calls = 0;

        public function call(string $location, ServiceMethods $method, array $payload): PlcResponse
        {
            $this->calls++;

            return new PlcResponse($method, $location, []);
        }
    };
    app()->instance(PlcTransport::class, $transport);

    expect(fn () => $call(app(LaravelPostPlc::class)))->toThrow(
        InvalidPlcConfiguration::class,
        'Austrian Post PLC credentials are incomplete. Configure client_id, org_unit_id and org_unit_guid.',
    )
        ->and($transport->calls)->toBe(0);
})->with(['client_id', 'org_unit_id', 'org_unit_guid'])->with([
    'request()' => [static fn (LaravelPostPlc $client): mixed => $client->request(ServiceMethods::CancelShipments, [])],
    'call()' => [static fn (LaravelPostPlc $client): mixed => $client->call(ServiceMethods::PerformEndOfDay, [])],
]);

it('rejects a profile endpoint that is a WSDL address', function (): void {
    config()->set('post-plc.profiles.store-b', [
        'client_id' => '223456',
        'org_unit_id' => '754321',
        'org_unit_guid' => '00000000-0000-0000-0000-000000000002',
        'endpoints' => ['production' => 'https://plc.post.at/Post.Webservice/ShippingService.svc?wsdl'],
    ]);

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
