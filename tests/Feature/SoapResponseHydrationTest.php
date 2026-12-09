<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ImportShipmentResult;
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\LaravelPostPlc;
use AlexanderPoellmann\LaravelPostPlc\Testing\FakePlcTransport;

it('hydrates wrapped SOAP parcels and tracking codes', function (string $method, bool $multiple): void {
    $parcel = (object) [
        'Weight' => 1.5,
        'ColloCodeList' => (object) ['ColloCodeRow' => (object) ['Code' => 'TRACK-1', 'NumberTypeID' => 1]],
    ];
    $client = new LaravelPostPlc(transport: new FakePlcTransport([
        $method.'Result' => (object) ['ColloRow' => $multiple ? [$parcel, $parcel] : $parcel],
        'imageData' => (object) ['string' => 'base64-image'],
    ]));
    $client->request(ServiceMethods::from($method), []);

    $result = $client->toObject();
    $parcels = $result->{$method.'Result'};

    expect($parcels)->toHaveCount($multiple ? 2 : 1)
        ->and($parcels[0]->Weight)->toBe(1.5)
        ->and($parcels[0]->ColloCodeList[0]->Code)->toBe('TRACK-1');

    if ($method === 'ImportShipmentReturnImage') {
        expect($result->imageData)->toBe(['base64-image']);
    }
})->with(['ImportShipment', 'ImportShipmentAndGenerateBarcode', 'ImportShipmentForce', 'ImportShipmentReturnImage'])
    ->with([false, true]);

it('hydrates wrapped parcels when using a response DTO directly', function (): void {
    $result = ImportShipmentResult::from([
        'ImportShipmentResult' => ['ColloRow' => ['Weight' => 2]],
    ]);

    expect($result->ImportShipmentResult[0]->Weight)->toBe(2.0);
});

it('preserves null, empty and already flat SOAP collections', function (mixed $payload, ?int $count): void {
    $result = ImportShipmentResult::from(['ImportShipmentResult' => $payload]);

    if ($count === null) {
        expect($result->ImportShipmentResult)->toBeNull();
    } else {
        expect($result->ImportShipmentResult)->toHaveCount($count);
    }
})->with([
    'null' => [null, null],
    'empty' => [[], 0],
    'empty SOAP object' => [new stdClass, 0],
    'flat list' => [[['Weight' => 1], ['Weight' => 2]], 2],
]);

it('hydrates the single groupage result with nested tracking codes', function (): void {
    $client = new LaravelPostPlc(transport: new FakePlcTransport([
        'CompleteGroupageShipmentResult' => (object) [
            'ColloCodeList' => (object) ['ColloCodeRow' => (object) ['Code' => 'PALLET-1', 'NumberTypeID' => 1]],
        ],
        'labelData' => 'base64-label',
    ]));
    $client->request(ServiceMethods::CompleteGroupageShipment, []);

    expect($client->toObject()->CompleteGroupageShipmentResult->ColloCodeList[0]->Code)->toBe('PALLET-1');
});

it('hydrates tracking codes from the ColloCodeRow items of a Post-shaped response', function (array $parcels): void {
    // PHP's SoapClient returns a single item as an object and several items as a list.
    $unwrap = static fn (array $items): object|array => count($items) === 1 ? $items[0] : $items;
    $colloRows = array_map(static fn (array $codes): object => (object) [
        'ColloCodeList' => (object) ['ColloCodeRow' => $unwrap(array_map(
            static fn (array $code): object => (object) [
                'Code' => $code[0],
                'NumberTypeID' => $code[1],
                'OUCarrierThirdPartyID' => $code[2],
            ],
            $codes,
        ))],
    ], $parcels);

    $client = new LaravelPostPlc(transport: new FakePlcTransport([
        'ImportShipmentResult' => (object) ['ColloRow' => $unwrap($colloRows)],
        'pdfData' => 'pdf-placeholder',
        'zplLabelData' => 'zpl-placeholder',
    ]));
    $client->request(ServiceMethods::ImportShipment, []);

    $result = $client->toObject()->ImportShipmentResult;

    expect($result)->toHaveCount(count($parcels));

    foreach ($parcels as $parcelIndex => $codes) {
        expect($result[$parcelIndex]->ColloCodeList)->toHaveCount(count($codes));

        foreach ($codes as $codeIndex => [$code, $numberType, $carrier]) {
            $hydrated = $result[$parcelIndex]->ColloCodeList[$codeIndex];

            expect($hydrated->Code)->toBe($code)
                ->and($hydrated->NumberTypeID)->toBe($numberType)
                ->and($hydrated->OUCarrierThirdPartyID)->toBe($carrier);
        }
    }
})->with([
    // The shapes of Post's sandbox answers (tests/Fixtures/plc/sandbox): OUCarrierThirdPartyID is nil,
    // and a parcel to DE carries the partner's 122201 code before Post's 213 code.
    '1 parcel with 1 code' => [[
        [['1000000000000010110300', 213, null]],
    ]],
    '1 parcel with 2 codes' => [[
        [['010000000000000000510115', 122201, null], ['1000000000000060802760', 213, null]],
    ]],
    '2 parcels with 1 code each' => [[
        [['1000000000000020110300', 213, null]],
        [['1000000000000030110300', 213, null]],
    ]],
    '2 parcels with 2 codes each' => [[
        [['010000000000000000510115', 122201, null], ['1000000000000060802760', 213, null]],
        [['010000000000000000520115', 122201, null], ['1000000000000070802760', 213, null]],
    ]],
]);
