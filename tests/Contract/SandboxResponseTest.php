<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\CancelShipmentResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\CancelShipmentsResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\CarrierServiceRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\GetAllowedServicesForCountryResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\GetAvailableTimeWindowsForPickupOrderResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ImportShipmentResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\PickupDateTimeWindowRow;
use AlexanderPoellmann\LaravelPostPlc\Enums\PlcCallOutcome;
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\LaravelPostPlc;
use AlexanderPoellmann\LaravelPostPlc\Resolvers\AllowedServicesResolver;
use AlexanderPoellmann\LaravelPostPlc\Shipping\PostPlcShippingAdapter;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\ContractData;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\PlcSoapFake;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\WireContract;
use AlexanderPoellmann\Shipping\Data\Address;
use AlexanderPoellmann\Shipping\Data\Parcel;
use AlexanderPoellmann\Shipping\Data\Shipment;

/*
 * Requests and responses recorded in Post's PLC sandbox on 2026-12-09; see
 * tests/Fixtures/plc/sandbox/README.md.
 */

function sandboxImport(string $call): ImportShipmentResult
{
    PlcSoapFake::install()->respondWithFixture("sandbox/{$call}.response.xml");

    $client = app(LaravelPostPlc::class);
    $client->request(ServiceMethods::ImportShipment, ContractData::minimalShipment(), asRow: true);

    /** @var ImportShipmentResult */
    return $client->toObject();
}

/** @param  list<int>  $grams */
function sandboxAdapterShipment(string $product, string $country, array $grams): mixed
{
    $recipient = $country === 'DE'
        ? new Address('Erika Musterfrau', 'Beispielweg', '10115', 'Berlin', 'DE', houseNumber: '3', email: 'erika@example.com', phone: '+49 30 0000000')
        : new Address('Max Mustermann', 'Testgasse', '1030', 'Wien', 'AT', houseNumber: '2', email: 'max@example.com', phone: '+43 1 0000001');

    return app(PostPlcShippingAdapter::class)
        ->forProduct($product)
        ->createShipment(new Shipment(
            sender: new Address('Musterfirma GmbH', 'Musterstraße', '1010', 'Wien', 'AT', houseNumber: '1', email: 'versand@example.com', phone: '+43 1 0000000'),
            recipient: $recipient,
            parcels: array_map(static fn (int $weight): Parcel => new Parcel($weight), $grams),
            reference: 'ORDER-1',
        ));
}

dataset('sandbox responses', [
    '01-GetAllowedServicesForCountry-AT',
    '02-GetAllowedServicesForCountry-DE',
    '03-ImportShipment-at-1-parcel',
    '04-ImportShipment-at-2-parcels',
    '06-ImportShipment-dates-t',
    '07-ImportShipment-de-return-fields',
    '08-ImportShipment-invalid-product',
    '09-ImportShipment-return-label',
    '10-GetAvailableTimeWindowsForPickupOrder-shipper',
    '11-CancelShipments-03',
    '11-CancelShipments-04',
    '11-CancelShipments-06',
    '11-CancelShipments-07',
    '11-CancelShipments-09',
    '12-ImportShipment-error-record-e1',
    '13-CancelShipments-e1-empty-list',
    '14-CancelShipments-e1-omitted-list',
    '15-ImportShipment-e1-resend-valid',
    '16-ImportShipment-error-record-e2',
    '17-ImportShipment-e2-resend-valid',
    '18-CancelShipments-e1',
    '19-CancelShipments-e2',
]);

it('validates every sandbox response against the PLC schema', function (string $call): void {
    $errors = WireContract::schemaErrors(WireContract::fixtureBody("sandbox/{$call}.response.xml"));

    expect($errors)->toBe([], "{$call}:\n".implode("\n", $errors));
})->with('sandbox responses');

it('validates every sandbox request against the PLC schema, except the space-separated date', function (string $call): void {
    $errors = WireContract::schemaErrors(WireContract::fixtureBody("sandbox/{$call}.request.xml"));

    if ($call === '05-ImportShipment-dates-space') {
        expect(implode("\n", $errors))->toContain('ShippingDateTimeFrom')->toContain('xs:dateTime');

        return;
    }

    expect($errors)->toBe([], "{$call}:\n".implode("\n", $errors));
})->with([
    '01-GetAllowedServicesForCountry-AT',
    '02-GetAllowedServicesForCountry-DE',
    '03-ImportShipment-at-1-parcel',
    '04-ImportShipment-at-2-parcels',
    '05-ImportShipment-dates-space',
    '06-ImportShipment-dates-t',
    '07-ImportShipment-de-return-fields',
    '08-ImportShipment-invalid-product',
    '09-ImportShipment-return-label',
    '10-GetAvailableTimeWindowsForPickupOrder-shipper',
    '11-CancelShipments-03',
    '11-CancelShipments-04',
    '11-CancelShipments-06',
    '11-CancelShipments-07',
    '11-CancelShipments-09',
    '12-ImportShipment-error-record-e1',
    '13-CancelShipments-e1-empty-list',
    '14-CancelShipments-e1-omitted-list',
    '15-ImportShipment-e1-resend-valid',
    '16-ImportShipment-error-record-e2',
    '17-ImportShipment-e2-resend-valid',
    '18-CancelShipments-e1',
    '19-CancelShipments-e2',
]);

it('reads the allowed services PLC returns for AT and DE', function (string $country, string $call, array $expected): void {
    config()->set('post-plc.capabilities.cache.enabled', false);
    PlcSoapFake::install()->respondWithFixture("sandbox/{$call}.response.xml");

    $services = app(AllowedServicesResolver::class)->forCountries($country);

    expect($services->productCodes())->toEqualCanonicalizing(array_column($expected, 0));

    foreach ($expected as [$code, $name]) {
        expect($services->product($code)?->name)->toBe($name)
            ->and($services->isContractProduct($code))->toBeFalse();
    }
})->with([
    'AT' => ['AT', '01-GetAllowedServicesForCountry-AT', [
        ['01', 'Post Express Österreich'],
        ['10', 'Paket Österreich'],
        ['17', 'Paket Kompakt'],
        ['28', 'Retourpaket'],
        ['31', 'Paket Premium Österreich B2B'],
    ]],
    'DE' => ['DE', '02-GetAllowedServicesForCountry-DE', [
        ['45', 'Premium Int. Outbound B2B'],
        ['46', 'Post Express International'],
        ['70', 'Paket Plus International'],
    ]],
]);

it('hydrates every sandbox CarrierServiceRow with toObject()', function (string $call, array $expected): void {
    PlcSoapFake::install()->respondWithFixture("sandbox/{$call}.response.xml");

    $client = app(LaravelPostPlc::class);
    $client->request(ServiceMethods::GetAllowedServicesForCountry, ['clientID' => TEST_CLIENT_ID, 'orgUnitID' => TEST_ORG_UNIT_ID, 'orgUnitGuid' => TEST_ORG_UNIT_GUID, 'countryList' => ['AT']]);
    $result = $client->toObject();

    expect($result)->toBeInstanceOf(GetAllowedServicesForCountryResult::class)
        ->and($result->errorCode)->toBeNull()
        ->and($result->errorMessage)->toBeNull();

    $services = [];

    /** @var CarrierServiceRow $service */
    foreach ($result->GetAllowedServicesForCountryResult ?? [] as $service) {
        // Post Express International (46) to DE comes with an empty <FeatureList/>, not i:nil.
        expect($service->FeatureList)->not->toBeNull()
            ->and($service->Contract)->toBeFalse();

        $services[$service->ThirdPartyID] = [$service->OrderID, count($service->FeatureList ?? [])];
    }

    expect($services)->toBe($expected);
})->with([
    'AT' => ['01-GetAllowedServicesForCountry-AT', ['01' => [3, 22], '10' => [2, 18], '17' => [33, 4], '28' => [10, 2], '31' => [1, 19]]],
    'DE' => ['02-GetAllowedServicesForCountry-DE', ['45' => [21, 5], '46' => [24, 0], '70' => [23, 14]]],
]);

it('hydrates the parcels and codes of each created sandbox shipment', function (string $call, array $parcels): void {
    $result = sandboxImport($call);

    expect($result->errorCode)->toBeNull()
        ->and($result->errorMessage)->toBeNull()
        ->and($result->zplLabelData)->toBeNull()
        ->and($result->shipmentDocuments)->toBeNull()
        ->and(base64_decode((string) $result->pdfData, true))->toStartWith('%PDF-')
        ->and($result->ImportShipmentResult)->toHaveCount(count($parcels));

    foreach ($parcels as $index => [$weight, $codes]) {
        $parcel = $result->ImportShipmentResult[$index];

        expect($parcel->Weight)->toBe($weight)
            ->and([$parcel->Length, $parcel->Width, $parcel->Height])->toBe([null, null, null])
            ->and($parcel->ColloArticleList)->toBeNull()
            ->and(WireContract::codeRows($parcel->ColloCodeList))->toBe($codes);
    }
})->with([
    '3: one parcel' => ['03-ImportShipment-at-1-parcel', [
        [1.2, [['1000000000000010110300', 213, null]]],
    ]],
    '4: two parcels' => ['04-ImportShipment-at-2-parcels', [
        [1.2, [['1000000000000020110300', 213, null]]],
        [3.4, [['1000000000000030110300', 213, null]]],
    ]],
    '6: dates with T' => ['06-ImportShipment-dates-t', [
        [1.2, [['1000000000000040110300', 213, null]]],
    ]],
    '7: product 45 to DE' => ['07-ImportShipment-de-return-fields', [
        [1.2, [['010000000000000000510115', 122201, null], ['1000000000000060802760', 213, null]]],
    ]],
    '9: Retourpaket' => ['09-ImportShipment-return-label', [
        [1.2, [['1000000000000070710100', 213, null]]],
    ]],
    '15: E1 sent again, valid' => ['15-ImportShipment-e1-resend-valid', [
        [1.2, [['1000000000000080110300', 213, null]]],
    ]],
    '17: E2 sent again, valid' => ['17-ImportShipment-e2-resend-valid', [
        [1.2, [['1000000000000090110300', 213, null]]],
    ]],
]);

it('returns the sandbox shipments through the shipping adapter', function (string $call, string $product, string $country, array $grams, array $trackingNumbers, array $aliases = []): void {
    PlcSoapFake::install()->respondWithFixture("sandbox/{$call}.response.xml");

    $result = sandboxAdapterShipment($product, $country, $grams);

    expect(array_map(strval(...), $result->trackingNumbers))->toBe($trackingNumbers)
        ->and(array_map(static fn ($number): array => $number->aliases, $result->trackingNumbers))
        ->toBe($aliases === [] ? array_fill(0, count($trackingNumbers), []) : $aliases)
        ->and($result->labels)->toHaveCount(1)
        ->and($result->labels[0]->contents)->toBe("%PDF-1.4\n")
        ->and($result->labels[0]->trackingNumber === null ? null : (string) $result->labels[0]->trackingNumber)
        ->toBe(count($trackingNumbers) === 1 ? $trackingNumbers[0] : null);
})->with([
    '3' => ['03-ImportShipment-at-1-parcel', '10', 'AT', [1200], ['1000000000000010110300']],
    '4' => ['04-ImportShipment-at-2-parcels', '10', 'AT', [1200, 3400], ['1000000000000020110300', '1000000000000030110300']],
    '6' => ['06-ImportShipment-dates-t', '10', 'AT', [1200], ['1000000000000040110300']],
    // Post's 213 code is the value; the partner's 122201 code, listed first, is an alias.
    '7' => ['07-ImportShipment-de-return-fields', '45', 'DE', [1200], ['1000000000000060802760'], [['010000000000000000510115']]],
    '9' => ['09-ImportShipment-return-label', '28', 'AT', [1200], ['1000000000000070710100']],
]);

it('classifies the sandbox errorCode response for an invalid product as rejected', function (): void {
    PlcSoapFake::install()->respondWithFixture('sandbox/08-ImportShipment-invalid-product.response.xml');

    $exception = expectPlcRequestException(fn () => sandboxAdapterShipment('999', 'AT', [1200]));

    expect($exception->method)->toBe(ServiceMethods::ImportShipment)
        ->and($exception->errorCode)->toBe('SN#10035')
        ->and($exception->errorMessage)->toBe('Es wurde kein korrektes Produkt gewählt.')
        ->and($exception->outcome)->toBe(PlcCallOutcome::Rejected)
        ->and($exception->mayHaveCreatedShipment())->toBeFalse()
        ->and($exception->response?->trackingCodes())->toBe([]);
});

it('hydrates the sandbox errorCode response with a parcel without codes and an error label', function (): void {
    $result = sandboxImport('08-ImportShipment-invalid-product');

    expect($result->errorCode)->toBe('SN#10035')
        ->and($result->ImportShipmentResult)->toHaveCount(1)
        ->and($result->ImportShipmentResult[0]->Weight)->toBe(1.2)
        ->and(WireContract::codeRows($result->ImportShipmentResult[0]->ColloCodeList))->toBe([])
        ->and($result->pdfData)->toBe('JVBERi0xLjQK')
        ->and($result->shipmentDocuments)->toBeNull();
});

it('hydrates the sandbox errorCode responses that left an error record under a shipment number', function (string $call): void {
    $result = sandboxImport($call);

    expect($result->errorCode)->toBe('SN#10035')
        ->and($result->errorMessage)->toBe('Es wurde kein korrektes Produkt gewählt.')
        ->and($result->ImportShipmentResult)->toHaveCount(1)
        ->and($result->ImportShipmentResult[0]->Weight)->toBe(1.2)
        ->and(WireContract::codeRows($result->ImportShipmentResult[0]->ColloCodeList))->toBe([])
        ->and($result->pdfData)->toBe('JVBERi0xLjQK')
        ->and($result->zplLabelData)->toBeNull()
        ->and($result->shipmentDocuments)->toBeNull();
})->with([
    'E1' => ['12-ImportShipment-error-record-e1'],
    'E2' => ['16-ImportShipment-error-record-e2'],
]);

it('classifies the sandbox SOAP fault for a space-separated date as rejected', function (): void {
    PlcSoapFake::install()->respondWithFixture('sandbox/05-ImportShipment-dates-space.response.xml');

    $exception = expectPlcRequestException(fn () => app(LaravelPostPlc::class)->request(ServiceMethods::ImportShipment, ContractData::minimalShipment(), asRow: true));

    expect($exception->getPrevious())->toBeInstanceOf(SoapFault::class)
        ->and($exception->errorCode)->toEndWith('DeserializationFailed')
        ->and($exception->errorMessage)->toContain("The value '2026-12-10 13:00:00' cannot be parsed as the type 'DateTime'")
        ->and($exception->outcome)->toBe(PlcCallOutcome::Rejected)
        ->and($exception->mayHaveCreatedShipment())->toBeFalse();
});

it('hydrates the sandbox pickup time windows with toObject()', function (): void {
    PlcSoapFake::install()->respondWithFixture('sandbox/10-GetAvailableTimeWindowsForPickupOrder-shipper.response.xml');

    $client = app(LaravelPostPlc::class);
    $client->request(ServiceMethods::GetAvailableTimeWindowsForPickupOrder, ['clientID' => TEST_CLIENT_ID, 'orgUnitID' => TEST_ORG_UNIT_ID, 'orgUnitGuid' => TEST_ORG_UNIT_GUID, 'pickupAddressRow' => ContractData::minimalAddress()]);
    $result = $client->toObject();

    expect($result)->toBeInstanceOf(GetAvailableTimeWindowsForPickupOrderResult::class)
        ->and($result->GetAvailableTimeWindowsForPickupOrderResult)->not->toBeNull();

    $windows = array_map(
        static fn (PickupDateTimeWindowRow $row): array => $row->toArray(),
        $result->GetAvailableTimeWindowsForPickupOrderResult?->all() ?? [],
    );

    expect($windows)->toBe([
        ['Date' => '2026-12-10T00:00:00', 'TimeFrom' => '06:00', 'TimeTo' => '16:00'],
        ['Date' => '2026-12-11T00:00:00', 'TimeFrom' => '06:00', 'TimeTo' => '16:00'],
        ['Date' => '2026-12-14T00:00:00', 'TimeFrom' => '06:00', 'TimeTo' => '16:00'],
        ['Date' => '2026-12-15T00:00:00', 'TimeFrom' => '06:00', 'TimeTo' => '16:00'],
        ['Date' => '2026-12-16T00:00:00', 'TimeFrom' => '06:00', 'TimeTo' => '16:00'],
    ])
        ->and($result->errorCode)->toBeNull()
        ->and($result->errorMessage)->toBeNull();
});

it('hydrates each sandbox cancellation result with toObject()', function (string $call, string $number): void {
    PlcSoapFake::install()->respondWithFixture("sandbox/{$call}.response.xml");

    $client = app(LaravelPostPlc::class);
    $client->request(ServiceMethods::CancelShipments, ['shipments' => [['ClientID' => TEST_CLIENT_ID, 'OrgUnitID' => TEST_ORG_UNIT_ID, 'OrgUnitGuid' => TEST_ORG_UNIT_GUID, 'Number' => $number, 'ColloCodeList' => ['1000000000000010110300']]]]);

    $hydrated = $client->toObject();

    expect($hydrated)->toBeInstanceOf(CancelShipmentsResult::class)
        ->and($hydrated->CancelShipmentsResult)->toHaveCount(1);

    $result = $hydrated->CancelShipmentsResult[0];

    expect($result)->toBeInstanceOf(CancelShipmentResult::class);

    expect($result->CancelSuccessful)->toBeTrue()
        ->and($result->ErrorCode)->toBeNull()
        ->and($result->ErrorMessage)->toBeNull()
        ->and($result->Number)->toBe($number);
})->with([
    ['11-CancelShipments-03', 'SBX-20261209-03'],
    ['11-CancelShipments-04', 'SBX-20261209-04'],
    ['11-CancelShipments-06', 'SBX-20261209-06'],
    ['11-CancelShipments-07', 'SBX-20261209-07'],
    ['11-CancelShipments-09', 'SBX-20261209-09'],
    ['18-CancelShipments-e1', 'SBX-20261209-E1'],
    ['19-CancelShipments-e2', 'SBX-20261209-E2'],
]);

it('hydrates the sandbox cancellation results for an error record sent without codes with toObject()', function (string $call): void {
    PlcSoapFake::install()->respondWithFixture("sandbox/{$call}.response.xml");

    $client = app(LaravelPostPlc::class);
    $client->request(ServiceMethods::CancelShipments, ['shipments' => [['ClientID' => TEST_CLIENT_ID, 'OrgUnitID' => TEST_ORG_UNIT_ID, 'OrgUnitGuid' => TEST_ORG_UNIT_GUID, 'Number' => 'SBX-20261209-E1', 'ColloCodeList' => []]]]);

    $hydrated = $client->toObject();

    expect($hydrated)->toBeInstanceOf(CancelShipmentsResult::class)
        ->and($hydrated->CancelShipmentsResult)->toHaveCount(1);

    $result = $hydrated->CancelShipmentsResult[0];

    expect($result)->toBeInstanceOf(CancelShipmentResult::class);

    expect($result->CancelSuccessful)->toBeFalse()
        ->and($result->ErrorCode)->toBe('SN#10020')
        ->and($result->ErrorMessage)->toBe('Es wurde keine Sendung mit den übergebenen Parametern gefunden.')
        ->and($result->Number)->toBe('SBX-20261209-E1');
})->with([
    'empty ColloCodeList' => ['13-CancelShipments-e1-empty-list'],
    'ColloCodeList omitted' => ['14-CancelShipments-e1-omitted-list'],
]);

it('sends the error record cancellations with an empty or no ColloCodeList', function (string $call, bool $listSent): void {
    $lists = WireContract::fixtureBody("sandbox/{$call}.request.xml")->getElementsByTagNameNS('http://post.ondot.at', 'ColloCodeList');

    expect($lists->length)->toBe($listSent ? 1 : 0);

    if ($listSent) {
        expect($lists->item(0)?->childNodes->length)->toBe(0);
    }
})->with([
    'empty ColloCodeList' => ['13-CancelShipments-e1-empty-list', true],
    'ColloCodeList omitted' => ['14-CancelShipments-e1-omitted-list', false],
]);

it('sends each cancellation with the codes its import received', function (string $import, string $cancel): void {
    $received = [];
    foreach (WireContract::fixtureBody("sandbox/{$import}.response.xml")->getElementsByTagName('Code') as $code) {
        $received[] = $code->textContent;
    }

    $sent = [];
    foreach (WireContract::fixtureBody("sandbox/{$cancel}.request.xml")->getElementsByTagNameNS('http://schemas.microsoft.com/2003/10/Serialization/Arrays', 'string') as $code) {
        $sent[] = $code->textContent;
    }

    expect($sent)->toBe($received)->not->toBe([]);
})->with([
    ['03-ImportShipment-at-1-parcel', '11-CancelShipments-03'],
    ['04-ImportShipment-at-2-parcels', '11-CancelShipments-04'],
    ['06-ImportShipment-dates-t', '11-CancelShipments-06'],
    ['07-ImportShipment-de-return-fields', '11-CancelShipments-07'],
    ['09-ImportShipment-return-label', '11-CancelShipments-09'],
    ['15-ImportShipment-e1-resend-valid', '18-CancelShipments-e1'],
    ['17-ImportShipment-e2-resend-valid', '19-CancelShipments-e2'],
]);
