<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Classes\Collo;
use AlexanderPoellmann\LaravelPostPlc\Classes\Shipment;
use AlexanderPoellmann\LaravelPostPlc\Configuration\PlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Contracts\PlcTransport;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\FeatureRow;
use AlexanderPoellmann\LaravelPostPlc\Enums\PlcCallOutcome;
use AlexanderPoellmann\LaravelPostPlc\Enums\PostProductCodes;
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcRequestException;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\ShipmentValidationException;
use AlexanderPoellmann\LaravelPostPlc\LaravelPostPlc;
use AlexanderPoellmann\LaravelPostPlc\Returns\ReturnLabelService;
use AlexanderPoellmann\LaravelPostPlc\Returns\ReturnShipmentFactory;
use AlexanderPoellmann\LaravelPostPlc\Testing\FakePlcTransport;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\ShipmentFixtures;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\RecordingSoapClientFactory;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\ScriptedSoapClient;
use AlexanderPoellmann\LaravelPostPlc\Transport\SoapPlcTransport;
use AlexanderPoellmann\LaravelPostPlc\Validation\ShipmentValidator;

/**
 * The parcels of an accepted response to $method, with one tracking code.
 *
 * @param  array<string, mixed>  $response
 * @return array<string, mixed>
 */
function acceptedReturn(ServiceMethods $method, array $response = []): array
{
    return [
        $method->value.'Result' => ['ColloRow' => [['ColloCodeList' => ['ColloCodeRow' => [['Code' => '1000000000000000000091', 'NumberTypeID' => 213]]]]]],
        ...$response,
    ];
}

it('creates a QR return through ImportShipmentAndGenerateBarcode', function (): void {
    $transport = new FakePlcTransport([
        ...acceptedReturn(ServiceMethods::ImportShipmentAndGenerateBarcode),
        'qrCode' => 'base64-qr',
        'code128' => 'base64-code128',
    ]);
    $client = new LaravelPostPlc(
        testConfiguration(),
        $transport,
    );
    $shipment = (new ReturnShipmentFactory($client))->fromAddresses(
        ShipmentFixtures::address('AT', true),
        ShipmentFixtures::address('AT', true),
    );

    $result = (new ReturnLabelService($client, app(ShipmentValidator::class)))->createQr($shipment);

    expect($result->qrCode)->toBe('base64-qr')
        ->and($transport->calls[0]['method'])->toBe(ServiceMethods::ImportShipmentAndGenerateBarcode)
        ->and($transport->calls[0]['payload']['row']['DeliveryServiceThirdPartyID'])->toBe('28');
});

it('rejects QR generation for a known international return product', function (): void {
    $transport = new FakePlcTransport;
    $client = new LaravelPostPlc(
        testConfiguration(),
        $transport,
    );
    $shipment = (new ReturnShipmentFactory($client))->fromAddresses(
        ShipmentFixtures::address('DE', true),
        ShipmentFixtures::address('AT', true),
        PostProductCodes::RetourpaketInternational,
    );

    expect(fn () => (new ReturnLabelService($client, app(ShipmentValidator::class)))->createQr($shipment))
        ->toThrow(InvalidArgumentException::class, 'The PLC mapping file lists QR-code generation only for Retourpaket (28) and for Business Paketmarke (179). Use createLabel() for other known return products.');
    expect($transport->calls)->toBe([]);
});

it('creates a printable international return with explicit parcel weights', function (): void {
    $transport = new FakePlcTransport(acceptedReturn(ServiceMethods::ImportShipment, ['pdfData' => 'base64-pdf']));
    $client = new LaravelPostPlc(transport: $transport);
    $outbound = (new Shipment)->using(PostProductCodes::PaketPremiumInternational)
        ->to(ShipmentFixtures::address('DE', true))->get();
    $shipment = (new ReturnShipmentFactory($client))->fromOutbound(
        $outbound,
        ShipmentFixtures::address('AT', true),
        PostProductCodes::RetourpaketInternational,
        parcels: [(new Collo)->weight(1)->get()],
    );

    $result = (new ReturnLabelService($client, app(ShipmentValidator::class)))->createLabel($shipment);
    $payload = $transport->calls[0]['payload']['row'];

    expect($result->pdfData)->toBe('base64-pdf')
        ->and($transport->calls[0]['method'])->toBe(ServiceMethods::ImportShipment)
        ->and($payload['PrinterObject']['LanguageID'])->toBe('PDF')
        ->and($payload['OUShipperAddress']['CountryID'])->toBe('DE')
        ->and($payload['OURecipientAddress']['CountryID'])->toBe('AT')
        ->and($payload['ColloList'][0]['Weight'])->toBe(1.0);
});

it('supports the documented Business Paketmarke QR workflow', function (): void {
    $transport = new FakePlcTransport(acceptedReturn(ServiceMethods::ImportShipmentAndGenerateBarcode, ['qrCode' => 'base64-qr']));
    $shipment = (new Shipment)->using(PostProductCodes::PaketOesterreich)
        ->withPrinter()->to(ShipmentFixtures::address())
        ->withFeatures([FeatureRow::businessParcelStamp()])->get();
    $service = new ReturnLabelService(new LaravelPostPlc(transport: $transport), app(ShipmentValidator::class));

    expect($service->createQr($shipment)->qrCode)->toBe('base64-qr');
});

it('rejects invalid return shipments before calling PLC', function (): void {
    $transport = new FakePlcTransport;
    $shipment = (new Shipment)->using(PostProductCodes::Retourpaket)->to(ShipmentFixtures::address('DE'))->get();
    $service = new ReturnLabelService(new LaravelPostPlc(transport: $transport), app(ShipmentValidator::class));

    expect(fn () => $service->createLabel($shipment))->toThrow(ShipmentValidationException::class);
    expect($transport->calls)->toBe([]);
});

/**
 * Call createLabel() with a domestic return or createQr() with a Retourpaket,
 * through a client on the given transport.
 */
function createReturn(string $operation, PlcTransport $transport): mixed
{
    $client = new LaravelPostPlc(transport: $transport);
    $shipment = (new ReturnShipmentFactory($client))->fromAddresses(
        ShipmentFixtures::address('AT', true),
        ShipmentFixtures::address('AT', true),
    );

    return (new ReturnLabelService($client, app(ShipmentValidator::class)))->{$operation}($shipment);
}

dataset('return operations', [
    'createLabel' => ['createLabel', ServiceMethods::ImportShipment],
    'createQr' => ['createQr', ServiceMethods::ImportShipmentAndGenerateBarcode],
]);

it('keeps the response when the collo codes of a return cannot be hydrated', function (string $operation, ServiceMethods $method): void {
    $transport = new FakePlcTransport([
        $method->value.'Result' => (object) ['ColloRow' => [
            (object) ['ColloCodeList' => (object) ['ColloCodeRow' => [
                (object) ['Code' => '1000000000000000000081', 'NumberTypeID' => 213],
                (object) ['Code' => 'CC000000081AT', 'NumberTypeID' => 1, 'OUCarrierThirdPartyID' => ['broken']],
            ]]],
        ]],
        'pdfData' => 'JVBERi0xLjQK',
        'qrCode' => 'iVBORw0KGgo=',
    ]);

    $exception = expectPlcResponseException(fn () => createReturn($operation, $transport));

    expect($exception->method)->toBe($method)
        ->and($exception->trackingCodes)->toBe(['1000000000000000000081', 'CC000000081AT'])
        ->and($exception->response->result['pdfData'])->toBe('JVBERi0xLjQK')
        ->and($exception->response->result['qrCode'])->toBe('iVBORw0KGgo=');
    $transport->assertSentCount(1);
})->with('return operations');

it('reports a return response without a tracking code as a shipment that may exist', function (string $operation, ServiceMethods $method, bool $withParcels): void {
    $response = $withParcels
        ? [$method->value.'Result' => ['ColloRow' => [['ColloCodeList' => null], ['ColloCodeList' => ['ColloCodeRow' => [['Code' => '', 'NumberTypeID' => 213]]]]]], 'pdfData' => 'JVBERi0xLjQK']
        : [];
    $transport = new FakePlcTransport($response);

    $exception = expectPlcResponseException(fn () => createReturn($operation, $transport));

    expect($exception->method)->toBe($method)
        ->and($exception->trackingCodes)->toBe([])
        ->and($exception->response->result)->toBe($response)
        ->and($exception->getPrevious())->toBeNull()
        ->and($exception->getMessage())->toBe("PLC responded to {$method->value} without a tracking code. The shipment may exist: look it up in PLC before resending it. \$exception->response->result holds the decoded response.");
    $transport->assertSentCount(1);
})->with('return operations')->with(['empty' => false, 'parcels without codes' => true]);

it('reports a return rejected with an errorCode as PlcRequestException with the response', function (string $operation, ServiceMethods $method): void {
    $transport = new FakePlcTransport(['errorCode' => 'SN#10005', 'errorMessage' => 'Ungültige KundenID']);

    $exception = expectPlcRequestException(fn () => createReturn($operation, $transport));

    expect($exception->method)->toBe($method)
        ->and($exception->errorCode)->toBe('SN#10005')
        ->and($exception->errorMessage)->toBe('Ungültige KundenID')
        ->and($exception->response?->result)->toBe(['errorCode' => 'SN#10005', 'errorMessage' => 'Ungültige KundenID'])
        ->and($exception->outcome)->toBe(PlcCallOutcome::Rejected)
        ->and($exception->mayHaveCreatedShipment())->toBeFalse();
})->with('return operations');

it('reports a return whose errorCode comes with tracking codes as a shipment that may exist', function (string $operation, ServiceMethods $method): void {
    $response = [
        $method->value.'Result' => ['ColloRow' => [['ColloCodeList' => ['ColloCodeRow' => [['Code' => '1000000000000000000111', 'NumberTypeID' => 213]]]]]],
        'pdfData' => 'JVBERi0xLjQK',
        'errorCode' => 'SN#10047',
        'errorMessage' => 'Es konnte kein korrekter Zustellfrächter ermittelt werden.',
    ];

    $exception = expectPlcRequestException(fn () => createReturn($operation, new FakePlcTransport($response)));

    expect($exception->method)->toBe($method)
        ->and($exception->outcome)->toBe(PlcCallOutcome::Unknown)
        ->and($exception->mayHaveCreatedShipment())->toBeTrue()
        ->and($exception->response?->result)->toBe($response)
        ->and($exception->getMessage())->toContain('The response also carries tracking codes 1000000000000000000111. The shipment may exist: look it up in PLC before resending it.');

    unset($response[$method->value.'Result']);

    expect(fn () => createReturn($operation, new FakePlcTransport($response)))->toThrow(
        fn (PlcRequestException $exception) => expect($exception->outcome)->toBe(PlcCallOutcome::Rejected),
    );
})->with('return operations');

it('reports a SOAP fault of a return as PlcRequestException', function (string $operation, ServiceMethods $method): void {
    $fault = new SoapFault('Server', 'PLC unavailable');
    $client = new ScriptedSoapClient(static fn (): never => throw $fault);

    expect(fn () => createReturn($operation, new SoapPlcTransport(new RecordingSoapClientFactory($client))))->toThrow(
        fn (PlcRequestException $exception) => expect($exception->method)->toBe($method)
            ->and($exception->getPrevious())->toBe($fault)
            ->and($exception->outcome)->toBe(PlcCallOutcome::Unknown)
            ->and($exception->mayHaveCreatedShipment())->toBeTrue(),
    );
})->with('return operations');

it('rejects a return row with another profile\'s credentials (shipment.credentials_mismatch)', function (string $operation, ServiceMethods $method, string $field, PlcConfiguration $rowConfiguration): void {
    $transport = new FakePlcTransport;
    $client = new LaravelPostPlc(
        testConfiguration(),
        $transport,
    );
    $shipment = (new ReturnShipmentFactory(new LaravelPostPlc($rowConfiguration, $transport)))->fromAddresses(
        ShipmentFixtures::address('AT', true),
        ShipmentFixtures::address('AT', true),
    );

    $exception = expectThrown(ShipmentValidationException::class, fn () => (new ReturnLabelService($client, app(ShipmentValidator::class)))->{$operation}($shipment));

    expect(array_map(fn ($error) => [$error->code, $error->path], $exception->result->errors()))
        ->toBe([['shipment.credentials_mismatch', $field]]);

    foreach ([TEST_CLIENT_ID, TEST_ORG_UNIT_ID, TEST_ORG_UNIT_GUID, '777001', '777002', '777003'] as $credential) {
        expect($exception->getMessage())->not->toContain($credential);
    }

    $transport->assertNothingSent();
})->with('return operations')->with([
    'ClientID' => ['ClientID', testConfiguration(clientId: '777001')],
    'OrgUnitID' => ['OrgUnitID', testConfiguration(orgUnitId: '777002')],
    'OrgUnitGuid' => ['OrgUnitGuid', testConfiguration(orgUnitGuid: '00000000-0000-0000-0000-000000777003')],
]);

it('sends a return row with the same credentials, the GUID in any case (shipment.credentials_mismatch)', function (string $operation, ServiceMethods $method): void {
    $transport = new FakePlcTransport(acceptedReturn($method));
    $client = new LaravelPostPlc(
        testConfiguration(orgUnitGuid: '00000000-0000-0000-0000-00000000000a'),
        $transport,
    );
    $shipment = (new ReturnShipmentFactory(new LaravelPostPlc(
        testConfiguration(orgUnitGuid: '00000000-0000-0000-0000-00000000000A'),
        $transport,
    )))->fromAddresses(ShipmentFixtures::address('AT', true), ShipmentFixtures::address('AT', true));

    (new ReturnLabelService($client, app(ShipmentValidator::class)))->{$operation}($shipment);

    expect($transport->calls)->toHaveCount(1)
        ->and($transport->calls[0]['method'])->toBe($method);
})->with('return operations');
