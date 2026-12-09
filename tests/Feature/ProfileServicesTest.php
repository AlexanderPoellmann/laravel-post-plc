<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Configuration\PlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Facades\LaravelPostPlc as PlcFacade;
use AlexanderPoellmann\LaravelPostPlc\Resolvers\AllowedServicesResolver;
use AlexanderPoellmann\LaravelPostPlc\Returns\ReturnLabelService;
use AlexanderPoellmann\LaravelPostPlc\Returns\ReturnShipmentFactory;
use AlexanderPoellmann\LaravelPostPlc\Shipping\PostPlcShippingAdapter;
use AlexanderPoellmann\LaravelPostPlc\Testing\FakePlcTransport;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\ShipmentFixtures;
use AlexanderPoellmann\Shipping\Data\Address;
use AlexanderPoellmann\Shipping\Data\Parcel;
use AlexanderPoellmann\Shipping\Data\Shipment;

const DEFAULT_ROW_CREDENTIALS = [
    'ClientID' => '123456',
    'OrgUnitID' => '654321',
    'OrgUnitGuid' => '00000000-0000-0000-0000-000000000001',
];

const STORE_B_ROW_CREDENTIALS = [
    'ClientID' => '223456',
    'OrgUnitID' => '754321',
    'OrgUnitGuid' => '00000000-0000-0000-0000-000000000002',
];

beforeEach(function (): void {
    // The default account sends to production, the profile to the sandbox.
    config()->set('post-plc.sandbox', false);
    config()->set('post-plc.profiles.store-b', [
        'client_id' => '223456',
        'org_unit_id' => '754321',
        'org_unit_guid' => '00000000-0000-0000-0000-000000000002',
        'identifier' => 'Store B',
        'sandbox' => true,
    ]);

    $this->fake = PlcFacade::fake(static fn (ServiceMethods $method): array => match ($method) {
        ServiceMethods::GetAllowedServicesForCountry => ['CarrierServiceRow' => [['ThirdPartyID' => '45', 'Contract' => true]]],
        default => ['ImportShipmentResult' => ['ColloRow' => [['ColloCodeList' => ['ColloCodeRow' => [
            ['Code' => '1000000000000000000131', 'NumberTypeID' => 213],
        ]]]]], 'pdfData' => base64_encode('%PDF-placeholder')],
    });
});

/** @return array{location: string, method: ServiceMethods, payload: array<string, mixed>} */
function sentCall(FakePlcTransport $fake, int $index): array
{
    return $fake->calls[$index];
}

it('sends a shipment of the shipping adapter for a profile to the profile endpoint with the profile credentials', function (): void {
    $shipment = new Shipment(
        sender: new Address('Musterabsender GmbH', 'Musterstraße', '1010', 'Wien', 'AT', houseNumber: '1'),
        recipient: new Address('Musterempfänger', 'Musterstraße', '1030', 'Wien', 'AT', houseNumber: '2'),
        parcels: [new Parcel(1000)],
        reference: 'ORDER-1',
    );
    $default = app(PostPlcShippingAdapter::class)->forProduct('10');

    $storeB = $default->forProfile('store-b');
    $storeB->createShipment($shipment);
    $default->createShipment($shipment);

    expect($storeB)->not->toBe($default)
        ->and(sentCall($this->fake, 0)['location'])->toBe(PlcConfiguration::SANDBOX_ENDPOINT)
        ->and(sentCall($this->fake, 0)['payload']['row'])->toMatchArray([...STORE_B_ROW_CREDENTIALS, 'CustomerProduct' => 'Store B', 'DeliveryServiceThirdPartyID' => '10'])
        ->and(sentCall($this->fake, 1)['location'])->toBe(PlcConfiguration::PRODUCTION_ENDPOINT)
        ->and(sentCall($this->fake, 1)['payload']['row'])->toMatchArray([...DEFAULT_ROW_CREDENTIALS, 'CustomerProduct' => 'PLC Tests']);
});

it('asks Post for the allowed services of a profile at the profile endpoint with the profile credentials', function (): void {
    $default = app(AllowedServicesResolver::class);

    $default->forProfile('store-b')->forCountries('DE');
    $default->forCountries('DE');

    expect(sentCall($this->fake, 0)['location'])->toBe(PlcConfiguration::SANDBOX_ENDPOINT)
        ->and(sentCall($this->fake, 0)['payload'])->toMatchArray([
            'clientID' => '223456',
            'orgUnitID' => '754321',
            'orgUnitGuid' => '00000000-0000-0000-0000-000000000002',
        ])
        ->and(sentCall($this->fake, 1)['location'])->toBe(PlcConfiguration::PRODUCTION_ENDPOINT)
        ->and(sentCall($this->fake, 1)['payload'])->toMatchArray([
            'clientID' => '123456',
            'orgUnitID' => '654321',
            'orgUnitGuid' => '00000000-0000-0000-0000-000000000001',
        ]);
    $this->fake->assertSentCount(2);
});

it('keeps the cached allowed services of a profile apart from those of the default account', function (): void {
    config()->set('post-plc.capabilities.cache.enabled', true);
    $default = app(AllowedServicesResolver::class);

    $default->forProfile('store-b')->forCountries('DE');
    $default->forProfile('store-b')->forCountries('DE');
    $default->forCountries('DE');

    $this->fake->assertSentCount(2);
});

it('builds return rows of a profile with the profile credentials and identifier', function (): void {
    $row = app(ReturnShipmentFactory::class)->forProfile('store-b')->fromAddresses(
        ShipmentFixtures::address('AT', true),
        ShipmentFixtures::address('AT', true),
    );
    $defaultRow = app(ReturnShipmentFactory::class)->fromAddresses(
        ShipmentFixtures::address('AT', true),
        ShipmentFixtures::address('AT', true),
    );

    expect($row->ClientID)->toBe('223456')
        ->and($row->OrgUnitID)->toBe('754321')
        ->and($row->OrgUnitGuid)->toBe('00000000-0000-0000-0000-000000000002')
        ->and($row->CustomerProduct)->toBe('Store B')
        ->and($defaultRow->ClientID)->toBe('123456');
});

it('sends a return label of a profile to the profile endpoint with the profile credentials', function (): void {
    $row = app(ReturnShipmentFactory::class)->forProfile('store-b')->fromAddresses(
        ShipmentFixtures::address('AT', true),
        ShipmentFixtures::address('AT', true),
    );

    app(ReturnLabelService::class)->forProfile('store-b')->createLabel($row);

    expect(sentCall($this->fake, 0)['method'])->toBe(ServiceMethods::ImportShipment)
        ->and(sentCall($this->fake, 0)['location'])->toBe(PlcConfiguration::SANDBOX_ENDPOINT)
        ->and(sentCall($this->fake, 0)['payload']['row'])->toMatchArray(STORE_B_ROW_CREDENTIALS);
});

it('takes the return label row and the endpoint from the same profile', function (): void {
    $default = app(ReturnLabelService::class);
    $storeB = $default->forProfile('store-b');

    $storeB->createLabel($storeB->factory()->fromAddresses(
        ShipmentFixtures::address('AT', true),
        ShipmentFixtures::address('AT', true),
    ));
    $default->createLabel($default->factory()->fromAddresses(
        ShipmentFixtures::address('AT', true),
        ShipmentFixtures::address('AT', true),
    ));

    expect($storeB)->not->toBe($default)
        ->and($storeB->factory())->not->toBe($default->factory())
        ->and(sentCall($this->fake, 0)['location'])->toBe(PlcConfiguration::SANDBOX_ENDPOINT)
        ->and(sentCall($this->fake, 0)['payload']['row'])->toMatchArray([...STORE_B_ROW_CREDENTIALS, 'CustomerProduct' => 'Store B'])
        ->and(sentCall($this->fake, 1)['location'])->toBe(PlcConfiguration::PRODUCTION_ENDPOINT)
        ->and(sentCall($this->fake, 1)['payload']['row'])->toMatchArray([...DEFAULT_ROW_CREDENTIALS, 'CustomerProduct' => 'PLC Tests']);
});

it('accepts a PlcConfiguration in forProfile() of every service', function (): void {
    $configuration = new PlcConfiguration(
        identifier: 'Store C',
        clientId: '323456',
        orgUnitId: '854321',
        orgUnitGuid: '00000000-0000-0000-0000-000000000003',
        sandbox: true,
        productionEndpoint: PlcConfiguration::PRODUCTION_ENDPOINT,
        sandboxEndpoint: 'https://store-c.example.test/plc',
    );
    $credentials = ['ClientID' => '323456', 'OrgUnitID' => '854321', 'OrgUnitGuid' => '00000000-0000-0000-0000-000000000003'];
    $returns = app(ReturnLabelService::class)->forProfile($configuration);

    app(PostPlcShippingAdapter::class)->forProfile($configuration)->forProduct('10')->createShipment(new Shipment(
        sender: new Address('Musterabsender GmbH', 'Musterstraße', '1010', 'Wien', 'AT', houseNumber: '1'),
        recipient: new Address('Musterempfänger', 'Musterstraße', '1030', 'Wien', 'AT', houseNumber: '2'),
        parcels: [new Parcel(1000)],
        reference: 'ORDER-1',
    ));
    app(AllowedServicesResolver::class)->forProfile($configuration)->forCountries('DE');
    $returns->createLabel(app(ReturnShipmentFactory::class)->forProfile($configuration)->fromAddresses(
        ShipmentFixtures::address('AT', true),
        ShipmentFixtures::address('AT', true),
    ));

    expect(array_column($this->fake->calls, 'location'))->toBe(array_fill(0, 3, 'https://store-c.example.test/plc'))
        ->and(sentCall($this->fake, 0)['payload']['row'])->toMatchArray([...$credentials, 'CustomerProduct' => 'Store C'])
        ->and(sentCall($this->fake, 1)['payload'])->toMatchArray(['clientID' => '323456', 'orgUnitID' => '854321', 'orgUnitGuid' => '00000000-0000-0000-0000-000000000003'])
        ->and(sentCall($this->fake, 2)['payload']['row'])->toMatchArray([...$credentials, 'CustomerProduct' => 'Store C']);
});
