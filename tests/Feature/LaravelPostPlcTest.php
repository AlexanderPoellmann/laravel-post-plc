<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Configuration\PlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ImportShipmentAndGenerateBarcodeResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ImportShipmentResult;
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\InvalidPlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcRequestException;
use AlexanderPoellmann\LaravelPostPlc\LaravelPostPlc;
use AlexanderPoellmann\LaravelPostPlc\Testing\FakePlcTransport;
use AlexanderPoellmann\LaravelPostPlc\Transport\PlcResponse;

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

it('rejects an endpoint that is a WSDL address when the configuration loads', function (string $key, string $value): void {
    config()->set($key, $value);

    expect(fn () => PlcConfiguration::fromConfig())->toThrow(InvalidPlcConfiguration::class, $value);
})->with([
    'production' => ['post-plc.endpoints.production', 'https://plc.post.at/Post.Webservice/ShippingService.svc?wsdl'],
    'sandbox' => ['post-plc.endpoints.sandbox', 'https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc?WSDL'],
]);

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
