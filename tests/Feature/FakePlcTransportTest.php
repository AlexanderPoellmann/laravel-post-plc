<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Configuration\PlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Contracts\PlcTransport;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ImportShipmentResult;
use AlexanderPoellmann\LaravelPostPlc\Enums\PostProductCodes;
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcRequestException;
use AlexanderPoellmann\LaravelPostPlc\Facades\LaravelPostPlc as PlcFacade;
use AlexanderPoellmann\LaravelPostPlc\LaravelPostPlc;
use AlexanderPoellmann\LaravelPostPlc\Resolvers\AllowedServicesResolver;
use AlexanderPoellmann\LaravelPostPlc\Returns\ReturnLabelService;
use AlexanderPoellmann\LaravelPostPlc\Returns\ReturnShipmentFactory;
use AlexanderPoellmann\LaravelPostPlc\Shipping\PostPlcShippingAdapter;
use AlexanderPoellmann\LaravelPostPlc\Testing\FakePlcTransport;
use AlexanderPoellmann\LaravelPostPlc\Transport\PlcResponse;
use AlexanderPoellmann\Shipping\Data\Address;
use AlexanderPoellmann\Shipping\Data\Parcel;
use AlexanderPoellmann\Shipping\Data\Shipment;
use PHPUnit\Framework\AssertionFailedError;

it('answers every call with the same response and records the calls', function (): void {
    $fake = (new FakePlcTransport)->responding(['pdfData' => 'JVBERi0xLjQK']);

    $first = $fake->call('https://plc.example.com/secure', ServiceMethods::ImportShipment, ['row' => ['Number' => 'ORDER-1']]);
    $second = $fake->call('https://plc.example.com/secure', ServiceMethods::PerformEndOfDay, []);

    expect($first)->toBeInstanceOf(PlcResponse::class)
        ->and($first->result)->toBe(['pdfData' => 'JVBERi0xLjQK'])
        ->and($first->method)->toBe(ServiceMethods::ImportShipment)
        ->and($first->location)->toBe('https://plc.example.com/secure')
        ->and($second->result)->toBe(['pdfData' => 'JVBERi0xLjQK'])
        ->and($fake->calls)->toBe([
            ['location' => 'https://plc.example.com/secure', 'method' => ServiceMethods::ImportShipment, 'payload' => ['row' => ['Number' => 'ORDER-1']]],
            ['location' => 'https://plc.example.com/secure', 'method' => ServiceMethods::PerformEndOfDay, 'payload' => []],
        ]);
});

it('answers calls from a sequence and throws when it is exhausted', function (): void {
    $fake = (new FakePlcTransport)->sequence(['errorCode' => null], (object) ['pdfData' => 'x']);

    expect($fake->call('l', ServiceMethods::ImportShipment, [])->result)->toBe(['errorCode' => null])
        ->and($fake->call('l', ServiceMethods::ImportShipment, [])->result)->toEqual((object) ['pdfData' => 'x'])
        ->and(fn () => $fake->call('l', ServiceMethods::CancelShipments, []))->toThrow(LogicException::class, 'no response left for CancelShipments');
});

it('computes responses with a handler that receives the method and payload', function (): void {
    $fake = (new FakePlcTransport)->using(
        static fn (ServiceMethods $method, array $payload): array => ['echo' => $method->value.':'.$payload['row']['Number']],
    );

    expect($fake->call('l', ServiceMethods::ImportShipment, ['row' => ['Number' => 'ORDER-2']])->result)
        ->toBe(['echo' => 'ImportShipment:ORDER-2']);
});

it('fails every call with the given exception', function (): void {
    $exception = new PlcRequestException(ServiceMethods::ImportShipment, 'Server', 'Unavailable');
    $fake = (new FakePlcTransport)->failing($exception);

    expect(fn () => $fake->call('l', ServiceMethods::ImportShipment, []))->toThrow($exception)
        ->and($fake->calls)->toHaveCount(1);
});

it('asserts what was sent', function (): void {
    $fake = new FakePlcTransport;
    $fake->assertNothingSent();

    $fake->call('l', ServiceMethods::ImportShipment, ['row' => ['Number' => 'ORDER-3']]);

    $fake->assertSent(ServiceMethods::ImportShipment);
    $fake->assertSent(ServiceMethods::ImportShipment, static fn (array $payload): bool => $payload['row']['Number'] === 'ORDER-3');
    $fake->assertSentCount(1);

    expect(fn () => $fake->assertSent(ServiceMethods::CancelShipments))->toThrow(AssertionFailedError::class, 'No PLC CancelShipments call was sent.')
        ->and(fn () => $fake->assertSent(ServiceMethods::ImportShipment, static fn (array $payload): bool => false))->toThrow(AssertionFailedError::class, 'matched the payload check')
        ->and(fn () => $fake->assertSentCount(2))->toThrow(AssertionFailedError::class)
        ->and(fn () => $fake->assertNothingSent())->toThrow(AssertionFailedError::class);
});

it('fakes the transport for the facade and every container-resolved service', function (): void {
    $client = app(LaravelPostPlc::class);
    $adapter = app(PostPlcShippingAdapter::class);
    $resolver = app(AllowedServicesResolver::class);
    $returns = app(ReturnLabelService::class);
    $factory = app(ReturnShipmentFactory::class);

    $fake = PlcFacade::fake([
        'ImportShipmentResult' => ['ColloRow' => [['ColloCodeList' => ['ColloCodeRow' => [['Code' => '1000000000000000000091', 'NumberTypeID' => 213]]]]]],
    ]);

    expect(app(PlcTransport::class))->toBe($fake)
        ->and(app(LaravelPostPlc::class))->not->toBe($client)
        ->and(app(PostPlcShippingAdapter::class))->not->toBe($adapter)
        ->and(app(AllowedServicesResolver::class))->not->toBe($resolver)
        ->and(app(ReturnLabelService::class))->not->toBe($returns)
        ->and(app(ReturnShipmentFactory::class))->not->toBe($factory);

    $result = app(PostPlcShippingAdapter::class)
        ->forProduct(PostProductCodes::PaketOesterreich)
        ->createShipment(new Shipment(
            sender: new Address('Musterabsender GmbH', 'Musterstraße', '1010', 'Wien', 'AT', houseNumber: '1'),
            recipient: new Address('Musterempfänger', 'Musterstraße', '1030', 'Wien', 'AT', houseNumber: '2'),
            parcels: [new Parcel(1000)],
            reference: 'ORDER-1',
        ));
    PlcFacade::request(ServiceMethods::ImportShipment, ['Number' => 'ORDER-4'], asRow: true);

    expect(array_map(strval(...), $result->trackingNumbers))->toBe(['1000000000000000000091'])
        ->and(PlcFacade::toObject())->toBeInstanceOf(ImportShipmentResult::class);
    $fake->assertSentCount(2);
    $fake->assertSent(ServiceMethods::ImportShipment, static fn (array $payload): bool => ($payload['row']['Number'] ?? null) === 'ORDER-4');
    $fake->assertSent(ServiceMethods::ImportShipment, static fn (array $payload): bool => $payload['row']['DeliveryServiceThirdPartyID'] === '10');
});

it('reaches the clients and services resolved before LaravelPostPlc::fake()', function (): void {
    config()->set('post-plc.profiles.store-b', [
        'client_id' => '223456',
        'org_unit_id' => '754321',
        'org_unit_guid' => '00000000-0000-0000-0000-000000000002',
        'sandbox' => true,
    ]);
    $adapter = app(PostPlcShippingAdapter::class)->forProduct(PostProductCodes::PaketOesterreich);
    $storeB = app(LaravelPostPlc::class)->forProfile('store-b');

    $fake = PlcFacade::fake([
        'ImportShipmentResult' => ['ColloRow' => [['ColloCodeList' => ['ColloCodeRow' => [['Code' => '1000000000000000000121', 'NumberTypeID' => 213]]]]]],
    ]);

    $result = $adapter->createShipment(new Shipment(
        sender: new Address('Musterabsender GmbH', 'Musterstraße', '1010', 'Wien', 'AT', houseNumber: '1'),
        recipient: new Address('Musterempfänger', 'Musterstraße', '1030', 'Wien', 'AT', houseNumber: '2'),
        parcels: [new Parcel(1000)],
        reference: 'ORDER-1',
    ));
    $storeB->request(ServiceMethods::PerformEndOfDay, []);

    expect(array_map(strval(...), $result->trackingNumbers))->toBe(['1000000000000000000121']);
    $fake->assertSentCount(2);
    $fake->assertSent(ServiceMethods::PerformEndOfDay, static fn (array $payload): bool => $payload === []);
});

it('keeps a transport that was passed to the client explicitly', function (): void {
    $explicit = new FakePlcTransport(['errorCode' => null]);
    $client = new LaravelPostPlc(transport: $explicit);

    $fake = PlcFacade::fake();
    $client->request(ServiceMethods::PerformEndOfDay, []);
    $client->forProfile(PlcConfiguration::fromConfig())->request(ServiceMethods::PerformEndOfDay, []);

    $explicit->assertSentCount(2);
    $fake->assertNothingSent();
});

it('accepts a handler, or nothing, in LaravelPostPlc::fake()', function (): void {
    $fake = PlcFacade::fake(static fn (ServiceMethods $method): array => ['method' => $method->value]);

    expect(PlcFacade::request(ServiceMethods::PerformEndOfDay, [])->result)->toBe(['method' => 'PerformEndOfDay']);

    PlcFacade::fake();

    expect(PlcFacade::request(ServiceMethods::PerformEndOfDay, [])->result)->toBe([])
        ->and($fake->calls)->toHaveCount(1);
});
