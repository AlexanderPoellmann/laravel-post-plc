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
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcResponseException;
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
 * The parcels of an accepted answer to $method, with one tracking code.
 *
 * @param  array<string, mixed>  $answer
 * @return array<string, mixed>
 */
function acceptedReturn(ServiceMethods $method, array $answer = []): array
{
    return [
        $method->value.'Result' => ['ColloRow' => [['ColloCodeList' => ['ColloCodeRow' => [['Code' => '1000000000000000000091', 'NumberTypeID' => 213]]]]]],
        ...$answer,
    ];
}

it('creates a QR return through ImportShipmentAndGenerateBarcode', function (): void {
    $transport = new FakePlcTransport([
        ...acceptedReturn(ServiceMethods::ImportShipmentAndGenerateBarcode),
        'qrCode' => 'base64-qr',
        'code128' => 'base64-code128',
    ]);
    $client = new LaravelPostPlc(
        new PlcConfiguration('test', '1', '2', '00000000-0000-0000-0000-00000000000a', false, 'https://plc.invalid', 'https://sandbox.invalid'),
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
        new PlcConfiguration('test', '1', '2', '00000000-0000-0000-0000-00000000000a', false, 'https://plc.invalid', 'https://sandbox.invalid'),
        $transport,
    );
    $shipment = (new ReturnShipmentFactory($client))->fromAddresses(
        ShipmentFixtures::address('DE', true),
        ShipmentFixtures::address('AT', true),
        PostProductCodes::RetourpaketInternational,
    );

    expect(fn () => (new ReturnLabelService($client, app(ShipmentValidator::class)))->createQr($shipment))
        ->toThrow(InvalidArgumentException::class, 'QR-code generation');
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

    try {
        createReturn($operation, $transport);
        test()->fail('Expected a PlcResponseException.');
    } catch (PlcResponseException $exception) {
        expect($exception->method)->toBe($method)
            ->and($exception->trackingCodes)->toBe(['1000000000000000000081', 'CC000000081AT'])
            ->and($exception->response->result['pdfData'])->toBe('JVBERi0xLjQK')
            ->and($exception->response->result['qrCode'])->toBe('iVBORw0KGgo=');
    }
    $transport->assertSentCount(1);
})->with('return operations');

it('reports a return answered without a tracking code as a shipment that may exist', function (string $operation, ServiceMethods $method, bool $withParcels): void {
    $answer = $withParcels
        ? [$method->value.'Result' => ['ColloRow' => [['ColloCodeList' => null], ['ColloCodeList' => ['ColloCodeRow' => [['Code' => '', 'NumberTypeID' => 213]]]]]], 'pdfData' => 'JVBERi0xLjQK']
        : [];
    $transport = new FakePlcTransport($answer);

    try {
        createReturn($operation, $transport);
        test()->fail('Expected a PlcResponseException.');
    } catch (PlcResponseException $exception) {
        expect($exception->method)->toBe($method)
            ->and($exception->trackingCodes)->toBe([])
            ->and($exception->response->result)->toBe($answer)
            ->and($exception->getPrevious()?->getMessage())->toBe('Post answered without a tracking code.')
            ->and($exception->getMessage())->toContain('The shipment may exist: look it up in PLC before sending it again.');
    }
    $transport->assertSentCount(1);
})->with('return operations')->with(['empty' => false, 'parcels without codes' => true]);

it('reports a return rejected with an errorCode as PlcRequestException with the response', function (string $operation, ServiceMethods $method): void {
    $transport = new FakePlcTransport(['errorCode' => 'SN#10005', 'errorMessage' => 'Ungültige KundenID']);

    try {
        createReturn($operation, $transport);
        test()->fail('Expected a PlcRequestException.');
    } catch (PlcRequestException $exception) {
        expect($exception->method)->toBe($method)
            ->and($exception->errorCode)->toBe('SN#10005')
            ->and($exception->errorMessage)->toBe('Ungültige KundenID')
            ->and($exception->response?->result)->toBe(['errorCode' => 'SN#10005', 'errorMessage' => 'Ungültige KundenID'])
            ->and($exception->outcome)->toBe(PlcCallOutcome::Rejected)
            ->and($exception->mayHaveCreatedShipment())->toBeFalse();
    }
})->with('return operations');

it('reports a return whose errorCode comes with tracking codes as a shipment that may exist', function (string $operation, ServiceMethods $method): void {
    $response = [
        $method->value.'Result' => ['ColloRow' => [['ColloCodeList' => ['ColloCodeRow' => [['Code' => '1000000000000000000111', 'NumberTypeID' => 213]]]]]],
        'pdfData' => 'JVBERi0xLjQK',
        'errorCode' => 'SN#10047',
        'errorMessage' => 'Es konnte kein korrekter Zustellfrächter ermittelt werden.',
    ];

    try {
        createReturn($operation, new FakePlcTransport($response));
        test()->fail('Expected a PlcRequestException.');
    } catch (PlcRequestException $exception) {
        expect($exception->method)->toBe($method)
            ->and($exception->outcome)->toBe(PlcCallOutcome::Unknown)
            ->and($exception->mayHaveCreatedShipment())->toBeTrue()
            ->and($exception->response?->result)->toBe($response)
            ->and($exception->getMessage())->toContain('together with tracking codes 1000000000000000000111; the shipment may exist.');
    }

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

it('rejects a return row whose credentials differ from the service\'s profile before sending (shipment.credentials_mismatch)', function (string $operation, ServiceMethods $method, string $field, PlcConfiguration $rowConfiguration): void {
    $transport = new FakePlcTransport;
    $client = new LaravelPostPlc(
        new PlcConfiguration('test', '111001', '111002', '00000000-0000-0000-0000-000000111003', false, 'https://plc.invalid', 'https://sandbox.invalid'),
        $transport,
    );
    $shipment = (new ReturnShipmentFactory(new LaravelPostPlc($rowConfiguration, $transport)))->fromAddresses(
        ShipmentFixtures::address('AT', true),
        ShipmentFixtures::address('AT', true),
    );

    try {
        (new ReturnLabelService($client, app(ShipmentValidator::class)))->{$operation}($shipment);
        test()->fail('Expected a ShipmentValidationException.');
    } catch (ShipmentValidationException $exception) {
        expect(array_map(fn ($error) => [$error->code, $error->path], $exception->result->errors()))
            ->toBe([['shipment.credentials_mismatch', $field]]);

        foreach (['111001', '111002', '111003', '777001', '777002', '777003'] as $credential) {
            expect($exception->getMessage())->not->toContain($credential);
        }
    }

    $transport->assertNothingSent();
})->with('return operations')->with([
    'ClientID' => ['ClientID', new PlcConfiguration('test', '777001', '111002', '00000000-0000-0000-0000-000000111003', false, 'https://plc.invalid', 'https://sandbox.invalid')],
    'OrgUnitID' => ['OrgUnitID', new PlcConfiguration('test', '111001', '777002', '00000000-0000-0000-0000-000000111003', false, 'https://plc.invalid', 'https://sandbox.invalid')],
    'OrgUnitGuid' => ['OrgUnitGuid', new PlcConfiguration('test', '111001', '111002', '00000000-0000-0000-0000-000000777003', false, 'https://plc.invalid', 'https://sandbox.invalid')],
]);

it('sends a return row with the service\'s credentials, the GUID in any case (shipment.credentials_mismatch)', function (string $operation, ServiceMethods $method): void {
    $transport = new FakePlcTransport(acceptedReturn($method));
    $client = new LaravelPostPlc(
        new PlcConfiguration('test', '111001', '111002', '00000000-0000-0000-0000-00000011100a', false, 'https://plc.invalid', 'https://sandbox.invalid'),
        $transport,
    );
    $shipment = (new ReturnShipmentFactory(new LaravelPostPlc(
        new PlcConfiguration('test', '111001', '111002', '00000000-0000-0000-0000-00000011100A', false, 'https://plc.invalid', 'https://sandbox.invalid'),
        $transport,
    )))->fromAddresses(ShipmentFixtures::address('AT', true), ShipmentFixtures::address('AT', true));

    (new ReturnLabelService($client, app(ShipmentValidator::class)))->{$operation}($shipment);

    expect($transport->calls)->toHaveCount(1)
        ->and($transport->calls[0]['method'])->toBe($method);
})->with('return operations');
