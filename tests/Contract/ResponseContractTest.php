<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\BuildGroupageShipmentResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\CancelPickupOrderResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\CarrierServiceRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ColloCodeRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ColloRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\CompleteGroupageShipmentResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ErrorRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ImportAddressResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ImportPickupOrderBusinessResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ImportShipmentAndGenerateBarcodeResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ImportShipmentForceResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ImportShipmentResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ImportShipmentReturnImageResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\PerformEndOfDayResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\PerformEndOfDaySelectResult;
use AlexanderPoellmann\LaravelPostPlc\Enums\CustomsOptions;
use AlexanderPoellmann\LaravelPostPlc\Enums\PostProductCodes;
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Enums\Units;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcResponseException;
use AlexanderPoellmann\LaravelPostPlc\LaravelPostPlc;
use AlexanderPoellmann\LaravelPostPlc\Resolvers\AllowedServicesResolver;
use AlexanderPoellmann\LaravelPostPlc\Shipping\PostPlcShippingAdapter;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\CapturingSoapClient;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\ContractData;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\PlcSoapFake;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\WireContract;
use AlexanderPoellmann\Shipping\Data\Address;
use AlexanderPoellmann\Shipping\Data\Parcel;
use AlexanderPoellmann\Shipping\Data\Shipment;
use Spatie\LaravelData\Data;

/** The SOAP body's first child of a fixture envelope, in a document of its own. */
function responseFixtureBody(string $path): DOMDocument
{
    $envelope = new DOMDocument;
    $envelope->load(CapturingSoapClient::fixtures().'/'.$path);

    $body = $envelope->getElementsByTagNameNS('http://schemas.xmlsoap.org/soap/envelope/', 'Body')->item(0);

    foreach ($body?->childNodes ?? [] as $child) {
        if ($child instanceof DOMElement) {
            $document = new DOMDocument;
            $document->appendChild($document->importNode($child, true));

            return $document;
        }
    }

    throw new LogicException("{$path} has an empty SOAP body.");
}

function hydrateResponseFixture(ServiceMethods $method, string $path): Data
{
    PlcSoapFake::install()->respondWithFixture($path);

    $client = app(LaravelPostPlc::class);
    $client->request($method, ContractData::minimalShipment(), asRow: true);

    return $client->toObject();
}

/**
 * @param  iterable<ColloCodeRow>  $codes
 * @return list<array{0: string, 1: int|string, 2: ?string}>
 */
function colloCodes(iterable $codes): array
{
    $result = [];

    foreach ($codes as $code) {
        $result[] = [$code->Code, $code->NumberTypeID, $code->OUCarrierThirdPartyID];
    }

    return $result;
}

it('keeps every response fixture valid against the PLC schema', function (string $path): void {
    $errors = WireContract::schemaErrors(responseFixtureBody($path));

    expect($errors)->toBe([], "{$path}:\n".implode("\n", $errors));
})->with([
    'samples/result.txt',
    'responses/ImportShipmentAndGenerateBarcode.single.xml',
    'responses/ImportShipmentAndGenerateBarcode.list.xml',
    'responses/ImportShipmentReturnImage.single.xml',
    'responses/ImportShipmentReturnImage.list.xml',
    'responses/ImportShipmentForce.single.xml',
    'responses/ImportShipmentForce.list.xml',
    'responses/CompleteGroupageShipment.single.xml',
    'responses/CompleteGroupageShipment.list.xml',
    'responses/GetAllowedServicesForCountry.single.xml',
    'responses/GetAllowedServicesForCountry.list.xml',
    'responses/PerformEndOfDaySelect.single.xml',
    'responses/PerformEndOfDaySelect.list.xml',
    'responses/PerformEndOfDay.xml',
    'responses/ImportPickupOrderBusiness.xml',
    'responses/CancelPickupOrder.xml',
    'responses/BuildGroupageShipment.xml',
    'responses/ImportAddress.xml',
]);

it('hydrates every parcel and collo code of Post\'s ImportShipment sample', function (): void {
    $result = hydrateResponseFixture(ServiceMethods::ImportShipment, 'samples/result.txt');

    expect($result)->toBeInstanceOf(ImportShipmentResult::class)
        ->and($result->ImportShipmentResult)->toHaveCount(2)
        ->and(colloCodes($result->ImportShipmentResult[0]->ColloCodeList))->toBe([['1000000500113230110301', 213, 'OEPAG-DEF']])
        ->and(colloCodes($result->ImportShipmentResult[1]->ColloCodeList))->toBe([['1000000500113240110308', 213, 'OEPAG-DEF']])
        ->and($result->ImportShipmentResult[0]->Weight)->toBe(17.0)
        ->and($result->ImportShipmentResult[1]->Weight)->toBe(5.0)
        ->and($result->ImportShipmentResult[0]->ColloArticleList)->toBeNull()
        ->and($result->pdfData)->toBe('JVBERi0xLjQK')
        ->and(base64_decode($result->pdfData, true))->toStartWith('%PDF-')
        ->and($result->zplLabelData)->toBeNull()
        ->and($result->errorCode)->toBeNull();
});

it('returns one tracking number per parcel of Post\'s ImportShipment sample from the shipping adapter', function (): void {
    PlcSoapFake::install()->respondWithFixture('samples/result.txt');

    $result = app(PostPlcShippingAdapter::class)
        ->forProduct(PostProductCodes::PaketOesterreich)
        ->createShipment(new Shipment(
            sender: new Address('Musterabsender GmbH', 'Musterstraße', '1010', 'Wien', 'AT', houseNumber: '1', email: 'versand@example.com'),
            recipient: new Address('Musterempfänger', 'Musterstraße', '1030', 'Wien', 'AT', houseNumber: '2', phone: '+43 1 0000000'),
            parcels: [new Parcel(17000), new Parcel(5000)],
            reference: 'ORDER-1',
        ));

    expect(array_map(strval(...), $result->trackingNumbers))->toBe(['1000000500113230110301', '1000000500113240110308'])
        ->and($result->labels)->toHaveCount(1)
        ->and($result->labels[0]->contents)->toBe("%PDF-1.4\n")
        ->and($result->labels[0]->trackingNumber)->toBeNull();
});

dataset('import shipment variants', [
    'ImportShipmentAndGenerateBarcode' => [ServiceMethods::ImportShipmentAndGenerateBarcode, ImportShipmentAndGenerateBarcodeResult::class, 'ImportShipmentAndGenerateBarcodeResult'],
    'ImportShipmentReturnImage' => [ServiceMethods::ImportShipmentReturnImage, ImportShipmentReturnImageResult::class, 'ImportShipmentReturnImageResult'],
    'ImportShipmentForce' => [ServiceMethods::ImportShipmentForce, ImportShipmentForceResult::class, 'ImportShipmentForceResult'],
]);

it('hydrates a single parcel with a single code and article', function (ServiceMethods $method, string $class, string $property): void {
    $result = hydrateResponseFixture($method, "responses/{$method->value}.single.xml");

    expect($result)->toBeInstanceOf($class)
        ->and($result->{$property})->toHaveCount(1);

    /** @var ColloRow $parcel */
    $parcel = $result->{$property}[0];

    expect(colloCodes($parcel->ColloCodeList))->toBe([['1000000000000000000011', 213, 'OEPAG-DEF']])
        ->and([$parcel->Weight, $parcel->Length, $parcel->Width, $parcel->Height])->toBe([1.2, 30, 20, 10])
        ->and($parcel->ColloArticleList)->toHaveCount(1)
        ->and($parcel->ColloArticleList[0]->ArticleName)->toBe('Musterartikel 1')
        ->and($parcel->ColloArticleList[0]->UnitID)->toBe(Units::Stueck)
        ->and($parcel->ColloArticleList[0]->CustomsOptionID)->toBe(CustomsOptions::VerkaufVonWaren)
        ->and($parcel->ColloArticleList[0]->Quantity)->toEqual(1)
        ->and($parcel->ColloArticleList[0]->ValueOfGoodsPerUnit)->toBe(9.9);

    match ($method) {
        ServiceMethods::ImportShipmentAndGenerateBarcode => expect([$result->pdfData, $result->zplLabelData, $result->qrCode, $result->code128])
            ->toBe(['JVBERi0xLjQK', '^XA^FO50,50^FDMuster^FS^XZ', 'iVBORw0KGgo=', 'iVBORw0KGgo=']),
        ServiceMethods::ImportShipmentReturnImage => expect($result->imageData)->toBe(['iVBORw0KGgo=']),
        default => expect([$result->pdfData, $result->zplLabelData])->toBe(['JVBERi0xLjQK', '^XA^FO50,50^FDMuster^FS^XZ']),
    };
})->with('import shipment variants');

it('hydrates several parcels with several codes and articles', function (ServiceMethods $method, string $class, string $property): void {
    $result = hydrateResponseFixture($method, "responses/{$method->value}.list.xml");

    expect($result)->toBeInstanceOf($class)
        ->and($result->{$property})->toHaveCount(2)
        ->and(colloCodes($result->{$property}[0]->ColloCodeList))->toBe([
            ['1000000000000000000021', 213, 'OEPAG-DEF'],
            ['CC000000021AT', 1, 'OEPAG-DEF'],
        ])
        ->and(colloCodes($result->{$property}[1]->ColloCodeList))->toBe([
            ['1000000000000000000022', 213, 'OEPAG-DEF'],
            ['CC000000022AT', 1, 'OEPAG-DEF'],
        ])
        ->and($result->{$property}[0]->ColloArticleList)->toHaveCount(2)
        ->and($result->{$property}[0]->ColloArticleList[1]->ArticleName)->toBe('Musterartikel 2')
        ->and($result->{$property}[1]->ColloArticleList)->toBeNull();

    if ($method === ServiceMethods::ImportShipmentReturnImage) {
        expect($result->imageData)->toBe(['iVBORw0KGgo=', 'R0lGODlhAQABAAAAACw=']);
    }
})->with('import shipment variants');

it('hydrates a CompleteGroupageShipment parcel with a single code', function (): void {
    $result = hydrateResponseFixture(ServiceMethods::CompleteGroupageShipment, 'responses/CompleteGroupageShipment.single.xml');

    expect($result)->toBeInstanceOf(CompleteGroupageShipmentResult::class)
        ->and(colloCodes($result->CompleteGroupageShipmentResult->ColloCodeList))->toBe([['1000000000000000000031', 213, 'OEPAG-DEF']])
        ->and($result->CompleteGroupageShipmentResult->Weight)->toBe(12.5)
        ->and($result->CompleteGroupageShipmentResult->ColloArticleList)->toBeNull()
        ->and($result->labelData)->toBe('JVBERi0xLjQK');
});

it('hydrates a CompleteGroupageShipment parcel with several codes and articles', function (): void {
    $result = hydrateResponseFixture(ServiceMethods::CompleteGroupageShipment, 'responses/CompleteGroupageShipment.list.xml');

    expect($result)->toBeInstanceOf(CompleteGroupageShipmentResult::class)
        ->and(colloCodes($result->CompleteGroupageShipmentResult->ColloCodeList))->toBe([
            ['1000000000000000000041', 213, 'OEPAG-DEF'],
            ['CC000000041AT', 1, null],
        ])
        ->and($result->CompleteGroupageShipmentResult->ColloArticleList)->toHaveCount(2)
        ->and($result->CompleteGroupageShipmentResult->ColloArticleList[0]->DeclarationOfOrigin)->toBeTrue()
        ->and($result->CompleteGroupageShipmentResult->ColloArticleList[1]->CustomsOptionID)->toBe(CustomsOptions::Dokumente)
        ->and($result->CompleteGroupageShipmentResult->ColloArticleList[1]->Quantity)->toBeNull();
});

it('parses a single allowed service with a single feature', function (): void {
    config()->set('post-plc.capabilities.cache.enabled', false);
    PlcSoapFake::install()->respondWithFixture('responses/GetAllowedServicesForCountry.single.xml');

    $services = app(AllowedServicesResolver::class)->forCountries('DE');

    expect($services->productCodes())->toBe(['45'])
        ->and($services->product('45')?->name)->toBe('Premium International')
        ->and($services->isContractProduct('45'))->toBeTrue()
        ->and($services->product('45')?->order)->toBe(1)
        ->and($services->featureCodesFor('45'))->toBe(['063'])
        ->and($services->product('45')?->features)->toBe(['063' => 'Zusatzversicherung']);
});

it('parses several allowed services with several features', function (): void {
    config()->set('post-plc.capabilities.cache.enabled', false);
    PlcSoapFake::install()->respondWithFixture('responses/GetAllowedServicesForCountry.list.xml');

    $services = app(AllowedServicesResolver::class)->forCountries(['DE', 'CH']);

    expect($services->productCodes())->toBe(['70', '45', '49'])
        ->and($services->product('45')?->features)->toBe(['022' => 'Nachnahme international', '063' => 'Zusatzversicherung'])
        ->and($services->product('70')?->features)->toBe(['004' => 'Zerbrechlich'])
        ->and($services->product('49')?->features)->toBe([])
        ->and($services->isContractProduct('70'))->toBeTrue()
        ->and($services->isContractProduct('45'))->toBeFalse();
});

it('hydrates CarrierServiceRow feature lists of one and several items', function (string $path, array $expected): void {
    PlcSoapFake::install()->respondWithFixture($path);

    $client = app(LaravelPostPlc::class);
    $client->request(ServiceMethods::GetAllowedServicesForCountry, ['clientID' => '123456', 'orgUnitID' => '654321', 'orgUnitGuid' => '00000000-0000-0000-0000-000000000001', 'countryList' => ['DE']]);

    // With SOAP_SINGLE_ELEMENT_ARRAYS a single row arrives as a one-element list as well.
    $rows = $client->toArray()['GetAllowedServicesForCountryResult']['CarrierServiceRow'];
    $features = [];

    expect($rows)->toBeList();

    foreach ($rows as $row) {
        $service = CarrierServiceRow::from($row);
        $features[$service->ThirdPartyID] = array_map(
            static fn ($feature): string => $feature->ThirdPartyID,
            $service->FeatureList?->all() ?? [],
        );
    }

    expect($features)->toBe($expected);
})->with([
    'single' => ['responses/GetAllowedServicesForCountry.single.xml', ['45' => ['063']]],
    'list' => ['responses/GetAllowedServicesForCountry.list.xml', ['45' => ['022', '063'], '70' => ['004'], '49' => []]],
]);

it('receives a list with one item as a one-element array', function (): void {
    PlcSoapFake::install()->respondWithFixture('responses/ImportShipmentAndGenerateBarcode.single.xml');

    $response = app(LaravelPostPlc::class)->request(ServiceMethods::ImportShipmentAndGenerateBarcode, ContractData::minimalShipment(), asRow: true);
    $parcels = $response->result->ImportShipmentAndGenerateBarcodeResult->ColloRow;

    expect($parcels)->toBeArray()->toHaveCount(1)
        ->and($parcels[0]->ColloCodeList->ColloCodeRow)->toBeArray()->toHaveCount(1)
        ->and($parcels[0]->ColloCodeList->ColloCodeRow[0]->Code)->toBe('1000000000000000000011')
        ->and($parcels[0]->ColloArticleList->ColloArticleRow)->toBeArray()->toHaveCount(1)
        ->and($response->trackingCodes())->toBe(['1000000000000000000011']);
});

it('keeps Post\'s answer when a created shipment cannot be hydrated', function (): void {
    $sample = (string) file_get_contents(CapturingSoapClient::fixtures().'/samples/result.txt');
    $broken = preg_replace('#<NumberTypeID>213</NumberTypeID>#', '<NumberTypeID i:nil="true"/>', $sample, 1);
    PlcSoapFake::install()->respondWith((string) $broken);

    try {
        app(PostPlcShippingAdapter::class)
            ->forProduct(PostProductCodes::PaketOesterreich)
            ->createShipment(new Shipment(
                sender: new Address('Musterabsender GmbH', 'Musterstraße', '1010', 'Wien', 'AT', houseNumber: '1', email: 'versand@example.com'),
                recipient: new Address('Musterempfänger', 'Musterstraße', '1030', 'Wien', 'AT', houseNumber: '2', phone: '+43 1 0000000'),
                parcels: [new Parcel(17000), new Parcel(5000)],
                reference: 'ORDER-1',
            ));
        test()->fail('Expected a PlcResponseException.');
    } catch (PlcResponseException $exception) {
        expect($exception->method)->toBe(ServiceMethods::ImportShipment)
            ->and($exception->trackingCodes)->toBe(['1000000500113230110301', '1000000500113240110308'])
            ->and($exception->response->result->pdfData)->toBe('JVBERi0xLjQK')
            ->and($exception->response->location)->toBe('https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc/secure');
    }
});

/** Send $method through the package's SOAP transport, answer with the fixture and hydrate the answer with toObject(). */
function hydrateOperationFixture(ServiceMethods $method, string $path): Data
{
    PlcSoapFake::install()->respondWithFixture($path);

    $client = app(LaravelPostPlc::class);
    $client->request($method, ['clientID' => '123456', 'orgUnitID' => '654321', 'orgUnitGuid' => '00000000-0000-0000-0000-000000000001']);

    return $client->toObject();
}

it('hydrates the PerformEndOfDaySelect answer with an errorList of one and several ErrorRows', function (string $path, ?string $document, array $errors): void {
    $result = hydrateOperationFixture(ServiceMethods::PerformEndOfDaySelect, $path);

    expect($result)->toBeInstanceOf(PerformEndOfDaySelectResult::class)
        ->and($result->PerformEndOfDaySelectResult)->toBe($document)
        ->and(array_map(
            static fn (ErrorRow $error): array => [$error->Code, $error->Message, $error->Reference],
            $result->errorList?->all() ?? [],
        ))->toBe($errors);
})->with([
    'single' => ['responses/PerformEndOfDaySelect.single.xml', 'JVBERi0xLjQK', [
        ['SN#10020', 'Es wurde keine Sendung mit den übergebenen Parametern gefunden.', '1000000000000000000051'],
    ]],
    'list, with nil fields' => ['responses/PerformEndOfDaySelect.list.xml', null, [
        ['SN#10020', 'Es wurde keine Sendung mit den übergebenen Parametern gefunden.', '1000000000000000000052'],
        [null, 'Musterfehler ohne Code und Referenz', null],
    ]],
]);

it('hydrates the answers that carry at most a result string and an error', function (ServiceMethods $method, string $path, string $class, array $expected): void {
    $result = hydrateOperationFixture($method, $path);

    expect($result)->toBeInstanceOf($class)
        ->and($result->toArray())->toBe($expected);
})->with([
    'PerformEndOfDay' => [ServiceMethods::PerformEndOfDay, 'responses/PerformEndOfDay.xml', PerformEndOfDayResult::class, ['PerformEndOfDayResult' => 'JVBERi0xLjQK', 'errorCode' => null, 'errorMessage' => null]],
    'ImportPickupOrderBusiness' => [ServiceMethods::ImportPickupOrderBusiness, 'responses/ImportPickupOrderBusiness.xml', ImportPickupOrderBusinessResult::class, ['ImportPickupOrderBusinessResult' => 'PICKUP-0001', 'errorCode' => null, 'errorMessage' => null]],
    'CancelPickupOrder' => [ServiceMethods::CancelPickupOrder, 'responses/CancelPickupOrder.xml', CancelPickupOrderResult::class, ['errorCode' => null, 'errorMessage' => null]],
    'BuildGroupageShipment, with an error' => [ServiceMethods::BuildGroupageShipment, 'responses/BuildGroupageShipment.xml', BuildGroupageShipmentResult::class, ['errorCode' => 'SN#10099', 'errorMessage' => 'Musterfehler für eine Sammelsendung']],
    'ImportAddress' => [ServiceMethods::ImportAddress, 'responses/ImportAddress.xml', ImportAddressResult::class, ['errorCode' => null, 'errorMessage' => null]],
]);
