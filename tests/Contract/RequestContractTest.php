<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\AddressRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\CancelShipmentRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\PickupDateTimeWindowRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\PickupOrderRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\PrinterRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\Requests\BuildGroupageShipmentRequest;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\Requests\CancelPickupOrderRequest;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\Requests\CancelShipmentsRequest;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\Requests\CompleteGroupageShipmentRequest;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\Requests\GetAllowedServicesForCountryRequest;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\Requests\GetAvailableTimeWindowsForPickupOrderRequest;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\Requests\ImportAddressRequest;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\Requests\ImportPickupOrderBusinessRequest;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\Requests\ImportPickupOrderRequest;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\Requests\PerformEndOfDayRequest;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\Requests\PerformEndOfDaySelectRequest;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ShipmentGroupageBuildingRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ShipmentGroupageCompletionRow;
use AlexanderPoellmann\LaravelPostPlc\Enums\LabelSizes;
use AlexanderPoellmann\LaravelPostPlc\Enums\PaperLayouts;
use AlexanderPoellmann\LaravelPostPlc\Enums\PickupLocationTypes;
use AlexanderPoellmann\LaravelPostPlc\Enums\PostProductCodes;
use AlexanderPoellmann\LaravelPostPlc\Enums\PrinterEncoding;
use AlexanderPoellmann\LaravelPostPlc\Enums\PrinterLanguages;
use AlexanderPoellmann\LaravelPostPlc\Enums\SecurePickupLocationTypes;
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcRequestException;
use AlexanderPoellmann\LaravelPostPlc\LaravelPostPlc;
use AlexanderPoellmann\LaravelPostPlc\Support\PayloadNormalizer;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\CapturingSoapClient;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\ContractData;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\PlcSoapFake;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\WireContract;
use AlexanderPoellmann\LaravelPostPlc\Transport\SoapPlcTransport;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

/**
 * Send a request through the package's real path and return what went over the wire.
 *
 * @return array{payload: array<string, mixed>, body: DOMDocument, client: CapturingSoapClient}
 */
function sendThroughContractClient(ServiceMethods $method, Data $data, bool $asRow): array
{
    $client = PlcSoapFake::install()->respondWithEmptyResponse($method->value);

    app(LaravelPostPlc::class)->request($method, $data, $asRow);

    $payload = PayloadNormalizer::request($data);

    return [
        'payload' => $asRow ? ['row' => $payload] : $payload,
        'body' => $client->lastRequestBody(),
        'client' => $client,
    ];
}

function contractCredentials(): array
{
    $configuration = ContractData::configuration();

    return [
        'clientID' => $configuration->clientId,
        'orgUnitID' => $configuration->orgUnitId,
        'orgUnitGuid' => $configuration->orgUnitGuid,
    ];
}

dataset('operations', [
    'ImportShipment (fully populated)' => [ServiceMethods::ImportShipment, fn (): Data => ContractData::fullShipment(), true],
    'ImportShipmentAndGenerateBarcode' => [ServiceMethods::ImportShipmentAndGenerateBarcode, fn (): Data => ContractData::minimalShipment(), true],
    'ImportShipmentReturnImage' => [ServiceMethods::ImportShipmentReturnImage, fn (): Data => ContractData::minimalShipment(), true],
    'ImportShipmentForce' => [ServiceMethods::ImportShipmentForce, fn (): Data => ContractData::minimalShipment(), true],
    'CancelShipments' => [ServiceMethods::CancelShipments, fn (): Data => new CancelShipmentsRequest(new DataCollection(CancelShipmentRow::class, [
        new CancelShipmentRow('123456', '654321', '00000000-0000-0000-0000-000000000001', 'SHIPMENT-0001', ['1000000000000000000001', '1000000000000000000002']),
        new CancelShipmentRow('123456', '654321', '00000000-0000-0000-0000-000000000001', 'SHIPMENT-0002', ['1000000000000000000003']),
    ])), false],
    'PerformEndOfDay' => [ServiceMethods::PerformEndOfDay, fn (): Data => new PerformEndOfDayRequest(...contractCredentials()), false],
    'PerformEndOfDaySelect' => [ServiceMethods::PerformEndOfDaySelect, fn (): Data => new PerformEndOfDaySelectRequest(
        ...contractCredentials(),
        colloCodeList: ['1000000000000000000001', '1000000000000000000002'],
    ), false],
    'GetAllowedServicesForCountry' => [ServiceMethods::GetAllowedServicesForCountry, fn (): Data => new GetAllowedServicesForCountryRequest(
        ...contractCredentials(),
        countryList: ['DE', 'CH'],
    ), false],
    'GetAvailableTimeWindowsForPickupOrder' => [ServiceMethods::GetAvailableTimeWindowsForPickupOrder, fn (): Data => new GetAvailableTimeWindowsForPickupOrderRequest(
        ...contractCredentials(),
        pickupAddressRow: ContractData::fullAddress('Abholung'),
    ), false],
    'ImportPickupOrderBusiness' => [ServiceMethods::ImportPickupOrderBusiness, fn (): Data => new ImportPickupOrderBusinessRequest(
        ...contractCredentials(),
        row: new PickupOrderRow(
            PickupAddress: ContractData::fullAddress('Abholung'),
            PickupDateTimeWindow: new PickupDateTimeWindowRow('2026-12-09T00:00:00', '08:00', '12:00'),
            NumberOfPackages: 3,
            ShipmentNumberList: ['SHIPMENT-0001', 'SHIPMENT-0002'],
            PickupLocationType: PickupLocationTypes::Secure,
            SecurePickupLocationType: SecurePickupLocationTypes::Other,
            OtherSecurePickupLocation: 'Hinter dem Tor',
            ContactPersonName: 'Max Mustermann',
            ContactPersonTel: '+43 1 0000000',
            ContactPersonEmail: 'abholung@example.com',
            Reference1: 'PICKUP-REF-1',
            Reference2: 'PICKUP-REF-2',
            AcceptTermsAndConditions: true,
        ),
    ), false],
    'ImportPickupOrderBusiness (pickup date as DateTimeImmutable)' => [ServiceMethods::ImportPickupOrderBusiness, fn (): Data => new ImportPickupOrderBusinessRequest(
        ...contractCredentials(),
        row: PickupOrderRow::from([
            'PickupAddress' => ContractData::minimalAddress(),
            'PickupDateTimeWindow' => [
                'Date' => new DateTimeImmutable('2026-12-08 23:00:00', new DateTimeZone('UTC')),
                'TimeFrom' => '08:00',
                'TimeTo' => '12:00',
            ],
            'NumberOfPackages' => 1,
            'PickupLocationType' => PickupLocationTypes::PersonalHandover,
            'ContactPersonName' => 'Max Mustermann',
            'AcceptTermsAndConditions' => true,
        ]),
    ), false],
    'CancelPickupOrder' => [ServiceMethods::CancelPickupOrder, fn (): Data => new CancelPickupOrderRequest(...contractCredentials(), pickupOrderNumber: 'PICKUP-0001'), false],
    'BuildGroupageShipment' => [ServiceMethods::BuildGroupageShipment, fn (): Data => new BuildGroupageShipmentRequest(
        ...contractCredentials(),
        row: new ShipmentGroupageBuildingRow('DE', PostProductCodes::PaketPremiumInternational, ['1000000000000000000001', '1000000000000000000002']),
    ), false],
    'CompleteGroupageShipment' => [ServiceMethods::CompleteGroupageShipment, fn (): Data => new CompleteGroupageShipmentRequest(
        ...contractCredentials(),
        row: new ShipmentGroupageCompletionRow('DE', PostProductCodes::PaketPremiumInternational, new PrinterRow(
            LanguageID: PrinterLanguages::ZPL2,
            LabelFormatID: LabelSizes::SHORT,
            PaperLayoutID: PaperLayouts::SHORT,
            Encoding: PrinterEncoding::WINDOWS,
        )),
    ), false],
    'ImportAddress' => [ServiceMethods::ImportAddress, fn (): Data => new ImportAddressRequest(
        ...contractCredentials(),
        addresses: new DataCollection(AddressRow::class, [
            ContractData::fullAddress('Adresse1'),
            ContractData::fullAddress('Adresse2', 'DE'),
        ]),
    ), false],
]);

it('sends a schema-valid body', function (ServiceMethods $method, Closure $data, bool $asRow): void {
    ['body' => $body, 'client' => $client] = sendThroughContractClient($method, $data(), $asRow);

    $errors = WireContract::schemaErrors($body);

    expect($errors)->toBe([], "{$method->value} is not valid against the PLC schema:\n".implode("\n", $errors)."\n\n".$body->saveXML())
        ->and($client->lastRequest()['method'])->toBe($method->value)
        ->and($body->documentElement?->localName)->toBe($method->value)
        ->and($body->documentElement?->namespaceURI)->toBe('http://post.ondot.at')
        ->and($client->requestedLocation)->toBe('https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc/secure')
        ->and($client->requestedWsdl)->toBe(SoapPlcTransport::bundledWsdl())
        ->and($client->requestedOptions['features'] & SOAP_SINGLE_ELEMENT_ARRAYS)->toBe(SOAP_SINGLE_ELEMENT_ARRAYS);
})->with('operations');

it('creates the SoapClient for the configured service address with the package\'s options', function (): void {
    ['client' => $client] = sendThroughContractClient(ServiceMethods::PerformEndOfDay, new PerformEndOfDayRequest(...contractCredentials()), false);

    expect($client->requestedWsdl)->toBe(SoapPlcTransport::bundledWsdl())
        ->and(realpath((string) $client->requestedWsdl))->toBe(realpath(dirname(__DIR__, 2).'/resources/wsdl/ShippingService.wsdl'))
        ->and($client->requestedLocation)->toBe(config('post-plc.endpoints.sandbox'))
        ->and($client->requestedOptions)->toBe([
            'location' => 'https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc/secure',
            'soap_version' => SOAP_1_1,
            'exceptions' => true,
            'encoding' => 'UTF-8',
            'features' => SOAP_SINGLE_ELEMENT_ARRAYS,
            // The bundled WSDL is never cached on disk; the client always traces for the transport.
            'cache_wsdl' => WSDL_CACHE_MEMORY,
            'connection_timeout' => 10,
            'keep_alive' => true,
            'trace' => true,
        ]);
});

it('sends production requests to the production service address', function (): void {
    config()->set('post-plc.sandbox', false);
    $client = PlcSoapFake::install()->respondWithEmptyResponse('PerformEndOfDay');

    app(LaravelPostPlc::class)->request(ServiceMethods::PerformEndOfDay, new PerformEndOfDayRequest(...contractCredentials()));

    expect($client->requestedLocation)->toBe('https://plc.post.at/Post.Webservice/ShippingService.svc/secure');
});

it('refuses to answer a request without a queued response', function (): void {
    PlcSoapFake::install();

    app(LaravelPostPlc::class)->request(ServiceMethods::PerformEndOfDay, new PerformEndOfDayRequest(...contractCredentials()));
})->throws(LogicException::class, 'no response queued for PerformEndOfDay');

it('drops nothing on the wire', function (ServiceMethods $method, Closure $data, bool $asRow): void {
    ['payload' => $payload, 'body' => $body] = sendThroughContractClient($method, $data(), $asRow);

    $missing = WireContract::missingPaths($payload, $body);

    expect($missing)->toBe([], "{$method->value} dropped these payload paths on the wire:\n".implode("\n", $missing)."\n\n".$body->saveXML());
})->with('operations');

it('sends every shipment field the package supports', function (): void {
    ['payload' => $payload] = sendThroughContractClient(ServiceMethods::ImportShipment, ContractData::fullShipment(), true);
    $row = $payload['row'];

    expect(array_keys($row))->toEqualCanonicalizing([
        'ClientID', 'OrgUnitID', 'OrgUnitGuid', 'PrinterObject', 'CostCenterThirdPartyID', 'Number',
        'DeliveryServiceThirdPartyID', 'ShippingDateTimeFrom', 'ShippingDateTimeTo', 'OUShipperAddress', 'OUShipperReference1', 'OUShipperReference2',
        'OURecipientAddress', 'OUImporterAddress', 'AlternativeReturnOrgUnitAddress', 'DeliveryInstruction',
        'MovementReferenceNumber', 'CustomsDescription', 'CustomDataBit1', 'CustomDataBit2', 'CustomerProduct',
        'RefBarcodeType', 'ReturnModeID', 'ReturnDays', 'ReturnOptionID', 'ColloList', 'ShipmentDocumentEntryList',
        'FeatureList', 'BusinessDocumentEntryList',
    ])
        ->and($row['ColloList'])->toHaveCount(2)
        ->and($row['ColloList'][0]['ColloCodeList'])->toHaveCount(3)
        ->and($row['ColloList'][0]['ColloArticleList'][0])->toHaveCount(12)
        ->and($row['FeatureList'])->toHaveCount(3)
        ->and($row['FeatureList'][1])->toHaveKeys(['Value1', 'Value2', 'Value3', 'Value4', 'Name'])
        ->and($row['ShipmentDocumentEntryList'][0])->toHaveCount(14)
        ->and($row['OUShipperAddress'])->toHaveCount(23);
});

it('rejects ImportPickupOrder, which is not a PLC operation', function (): void {
    PlcSoapFake::install();

    $request = new ImportPickupOrderRequest(
        ...contractCredentials(),
        row: new PickupOrderRow(
            PickupAddress: ContractData::minimalAddress(),
            PickupDateTimeWindow: new PickupDateTimeWindowRow('2026-12-09T00:00:00', '08:00', '12:00'),
            NumberOfPackages: 1,
            ShipmentNumberList: null,
            PickupLocationType: PickupLocationTypes::PersonalHandover,
            SecurePickupLocationType: null,
            OtherSecurePickupLocation: null,
            ContactPersonName: 'Max Mustermann',
            ContactPersonTel: null,
            ContactPersonEmail: null,
            Reference1: null,
            Reference2: null,
            AcceptTermsAndConditions: true,
        ),
    );

    expect(fn () => app(LaravelPostPlc::class)->request(ServiceMethods::ImportPickupOrder, $request))->toThrow(
        fn (PlcRequestException $exception) => expect($exception->getMessage())->toContain('Function ("ImportPickupOrder") is not a valid method for this service')
            ->and($exception->getPrevious())->toBeInstanceOf(SoapFault::class),
    );
});

it('notices a key that SoapClient silently drops', function (): void {
    $client = PlcSoapFake::install()->respondWithEmptyResponse('PerformEndOfDay');

    app(LaravelPostPlc::class)->request(ServiceMethods::PerformEndOfDay, [...contractCredentials(), 'orgUnitGUID' => 'x']);

    expect(WireContract::missingPaths([...contractCredentials(), 'orgUnitGUID' => 'x'], $client->lastRequestBody()))
        ->toBe(['orgUnitGUID']);
});

it('notices a body that breaks the schema', function (): void {
    $body = new DOMDocument;
    $body->loadXML('<PerformEndOfDay xmlns="http://post.ondot.at"><clientID>not-a-number</clientID><Unknown/></PerformEndOfDay>');

    expect(WireContract::schemaErrors($body))->not->toBe([]);
});

it('sends no CustomerProduct when no identifier is configured', function (): void {
    config()->set('app.name', 'A Laravel application name');
    config()->set('post-plc.identifier', null);
    config()->set('services.post-plc.identifier', null);

    $shipment = ContractData::minimalShipment();
    ['body' => $body] = sendThroughContractClient(ServiceMethods::ImportShipment, $shipment, true);
    $xpath = new DOMXPath($body);
    $xpath->registerNamespace('p', 'http://post.ondot.at');

    expect($shipment->CustomerProduct)->toBeNull()
        ->and(PayloadNormalizer::request($shipment))->not->toHaveKey('CustomerProduct')
        ->and($xpath->query('//p:CustomerProduct')?->length)->toBe(0)
        ->and($xpath->evaluate('string(//p:row/p:ClientID)'))->toBe('123456')
        ->and(WireContract::schemaErrors($body))->toBe([]);
});

it('sends the configured identifier as CustomerProduct', function (): void {
    config()->set('post-plc.identifier', 'Shop AT');

    ['body' => $body] = sendThroughContractClient(ServiceMethods::ImportShipment, ContractData::minimalShipment(), true);
    $xpath = new DOMXPath($body);
    $xpath->registerNamespace('p', 'http://post.ondot.at');

    expect($xpath->evaluate('string(//p:row/p:CustomerProduct)'))->toBe('Shop AT');
});

it('sends dates as xs:dateTime in Austrian local time without an offset', function (): void {
    ['body' => $body] = sendThroughContractClient(ServiceMethods::ImportShipment, ContractData::fullShipment(), true);
    $xpath = new DOMXPath($body);
    $xpath->registerNamespace('p', 'http://post.ondot.at');
    $xpath->registerNamespace('m', 'http://Core.Model');

    expect($xpath->evaluate('string(//p:ShippingDateTimeFrom)'))->toBe('2026-12-09T13:00:00')
        ->and($xpath->evaluate('string(//p:ShippingDateTimeTo)'))->toBe('2026-12-09T18:00:00')
        ->and($xpath->evaluate('string(//m:DocumentDate)'))->toBe('2026-12-01T00:00:00');
});

it('sends xs:decimal values as plain numbers, also when they were given as strings', function (): void {
    $wire = static function (DOMDocument $body, string $element): array {
        $xpath = new DOMXPath($body);
        $xpath->registerNamespace('p', 'http://post.ondot.at');

        return array_map(static fn (DOMNode $node): string => $node->textContent, iterator_to_array($xpath->query("//p:{$element}") ?: []));
    };

    ['body' => $full] = sendThroughContractClient(ServiceMethods::ImportShipment, ContractData::fullShipment(), true);

    expect($wire($full, 'Weight'))->toBe(['2.5', '1'])
        ->and($wire($full, 'Quantity'))->toBe(['2', '1'])
        ->and($wire($full, 'ValueOfGoodsPerUnit'))->toBe(['19.9', '5.5'])
        ->and($wire($full, 'ConsumerUnitNetWeight'))->toBe(['0.4', '0.2']);

    $fromStrings = ContractData::minimalShipment()::from([
        ...ContractData::minimalShipment()->toArray(),
        'ColloList' => [[
            'Weight' => '1.2500',
            'ColloArticleList' => [
                ['ArticleName' => 'Musterartikel', 'Quantity' => '2', 'ValueOfGoodsPerUnit' => '19.90', 'ConsumerUnitNetWeight' => '0.4000', 'CustomsOptionID' => 1],
                ['ArticleName' => 'Zweiter Musterartikel', 'Quantity' => '1.5', 'ValueOfGoodsPerUnit' => 3, 'ConsumerUnitNetWeight' => 1, 'CustomsOptionID' => 1],
            ],
        ]],
    ]);
    ['body' => $body] = sendThroughContractClient(ServiceMethods::ImportShipment, $fromStrings, true);

    expect($wire($body, 'Weight'))->toBe(['1.25'])
        ->and($wire($body, 'Quantity'))->toBe(['2', '1.5'])
        ->and($wire($body, 'ValueOfGoodsPerUnit'))->toBe(['19.9', '3'])
        ->and($wire($body, 'ConsumerUnitNetWeight'))->toBe(['0.4', '1'])
        ->and(WireContract::schemaErrors($body))->toBe([]);
});

it('sends a pickup date given as DateTimeImmutable in Austrian local time', function (): void {
    ['body' => $body] = sendThroughContractClient(ServiceMethods::ImportPickupOrderBusiness, new ImportPickupOrderBusinessRequest(
        ...contractCredentials(),
        row: PickupOrderRow::from([
            'PickupAddress' => ContractData::minimalAddress(),
            'PickupDateTimeWindow' => [
                'Date' => new DateTimeImmutable('2026-12-08 23:00:00', new DateTimeZone('UTC')),
                'TimeFrom' => '08:00',
                'TimeTo' => '12:00',
            ],
            'NumberOfPackages' => 1,
            'PickupLocationType' => PickupLocationTypes::PersonalHandover,
            'ContactPersonName' => 'Max Mustermann',
            'AcceptTermsAndConditions' => true,
        ]),
    ), false);
    $xpath = new DOMXPath($body);
    $xpath->registerNamespace('p', 'http://post.ondot.at');

    expect($xpath->evaluate('string(//p:PickupDateTimeWindow/p:Date)'))->toBe('2026-12-09T00:00:00');
});
