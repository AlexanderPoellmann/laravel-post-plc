<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Tests\Support\TrackingFixtures;
use AlexanderPoellmann\LaravelPostPlc\Tracking\ParcelEvent;
use AlexanderPoellmann\LaravelPostPlc\Tracking\ShipmentTracking;
use AlexanderPoellmann\LaravelPostPlc\Tracking\TrackedParcel;
use AlexanderPoellmann\LaravelPostPlc\Tracking\TrackingStep;
use Carbon\CarbonImmutable;

it('reads the shipment fields of the recorded response', function (): void {
    $tracking = ShipmentTracking::from(TrackingFixtures::response());

    expect($tracking->CustomerIdentCode)->toBe('12345')
        ->and($tracking->CustomerShipmentNr)->toBe('SBX-20261210-01')
        ->and($tracking->ShpRefNr)->toBeNull()
        ->and($tracking->CostCenterRefNr)->toBeNull()
        ->and($tracking->AlternativeRefNr)->toBeNull()
        ->and($tracking->DeliveryDay)->toBeInstanceOf(CarbonImmutable::class)
        ->and($tracking->DeliveryDay->format(DATE_ATOM))->toBe('2026-12-14T00:00:00+01:00')
        ->and($tracking->DeliveryTimeFrameFrom)->toBeNull()
        ->and($tracking->DeliveryTimeFrameTo)->toBeNull()
        ->and($tracking->ProductName)->toBe('Paket Premium Österreich B2B')
        ->and($tracking->SapOrderNr)->toBe([])
        ->and($tracking->SapInvoiceNr)->toBe([])
        ->and($tracking->Parcels)->toHaveCount(1)
        ->and($tracking->Parcels[0])->toBeInstanceOf(TrackedParcel::class);
});

it('reads the parcel and its events in the recorded response', function (): void {
    $parcel = ShipmentTracking::from(TrackingFixtures::response())->Parcels[0];
    [$announced, $distributed] = $parcel->ParcelEvents;

    expect($parcel->IdentCode)->toBe(TrackingFixtures::PARCEL)
        ->and($parcel->ReferenceIdentCode)->toBe(TrackingFixtures::PARCEL)
        ->and($parcel->ReferencedParcelIdentCode)->toBeNull()
        ->and($parcel->ColliRefNr)->toBeNull()
        ->and($parcel->Weight)->toBe(0.04)
        ->and($parcel->ParcelEvents)->toHaveCount(2)
        ->and($announced)->toBeInstanceOf(ParcelEvent::class)
        ->and($announced->EventPostalCode)->toBeNull()
        ->and($announced->EventTimestamp->format('Y-m-d H:i:s e'))->toBe('2026-12-10 10:56:40 Europe/Vienna')
        ->and($announced->ParcelEventReasonCode)->toBe('SE')
        ->and($announced->ParcelEventTypeCode)->toBe('AVI')
        ->and($announced->TrackingState)->toBe('AV')
        ->and($announced->EndOfStorageDate)->toBeNull()
        ->and($announced->Amount)->toBeNull()
        ->and($distributed->EventCountry)->toBe('AT')
        ->and($distributed->EventPostalCode)->toBe('1005')
        ->and($distributed->EventTimestamp->format(DATE_ATOM))->toBe('2026-12-11T19:56:04+01:00')
        ->and($distributed->ParcelEventReasonDescription)->toBe('Sendung in Verteilung')
        ->and($distributed->ParcelEventReasonDescriptionEn)->toBe('Item distributed')
        ->and($parcel->latestEvent())->toBe($distributed);
});

it('reads the progress steps of the recorded response', function (): void {
    $parcel = ShipmentTracking::from(TrackingFixtures::response())->Parcels[0];

    expect(array_map(static fn (TrackingStep $step): array => $step->toArray(), $parcel->steps()))->toBe([
        ['IconCode' => 'AN', 'IconStatus' => true, 'IconOrder' => 1],
        ['IconCode' => 'IV', 'IconStatus' => true, 'IconOrder' => 2],
        ['IconCode' => 'IZ', 'IconStatus' => false, 'IconOrder' => 3],
        ['IconCode' => 'ZU', 'IconStatus' => false, 'IconOrder' => 4],
    ])->and($parcel->reachedStep()?->IconCode)->toBe('IV');
});

it('reads every field the documentation names', function (): void {
    $tracking = ShipmentTracking::from(TrackingFixtures::response([
        'ShpRefNr' => 'REF-1',
        'CostCenterRefNr' => 'KST-1',
        'AlternativeRefNr' => 'ALT-1',
        'DeliveryTimeFrameFrom' => '09:00:00',
        'DeliveryTimeFrameTo' => '12:00:00.1234567',
        'SapOrderNr' => ['1', '2'],
        'SapInvoiceNr' => ['3'],
        'Parcels' => [[
            ...TrackingFixtures::response()['Parcels'][0],
            'ReferencedParcelIdentCode' => '1012345500000000000030',
            'ColliRefNr' => 'COLLI-1',
            'Weight' => 2,
            'ParcelEvents' => [[
                ...TrackingFixtures::response()['Parcels'][0]['ParcelEvents'][1],
                'EventLocation' => 'Musterstadt',
                'ConsigneeName' => 'Erika Mustermann',
                'Remark' => 'Remark',
                'BranchKey' => '1000',
                'Depository' => '1010',
                'EndOfStorageDate' => '2026-12-28T00:00:00',
                'PickupCode' => 'ABC123',
                'Amount' => '199.99',
                'PickupLink' => 'https://www.example.com/pickup',
            ]],
        ]],
    ]));
    $parcel = $tracking->Parcels[0];
    $event = $parcel->ParcelEvents[0];

    expect([$tracking->ShpRefNr, $tracking->CostCenterRefNr, $tracking->AlternativeRefNr])->toBe(['REF-1', 'KST-1', 'ALT-1'])
        ->and([$tracking->DeliveryTimeFrameFrom, $tracking->DeliveryTimeFrameTo])->toBe(['09:00:00', '12:00:00.1234567'])
        ->and([$tracking->SapOrderNr, $tracking->SapInvoiceNr])->toBe([['1', '2'], ['3']])
        ->and([$parcel->ReferencedParcelIdentCode, $parcel->ColliRefNr, $parcel->Weight])->toBe(['1012345500000000000030', 'COLLI-1', 2.0])
        ->and([$event->EventLocation, $event->ConsigneeName, $event->Remark])->toBe(['Musterstadt', 'Erika Mustermann', 'Remark'])
        ->and([$event->BranchKey, $event->Depository, $event->PickupCode])->toBe(['1000', '1010', 'ABC123'])
        ->and([$event->Amount, $event->PickupLink])->toBe([199.99, 'https://www.example.com/pickup'])
        ->and($event->EndOfStorageDate?->format(DATE_ATOM))->toBe('2026-12-28T00:00:00+01:00');
});

it('reads an empty string as null in every optional field', function (): void {
    $event = array_map(static fn (): string => '', TrackingFixtures::response()['Parcels'][0]['ParcelEvents'][0]);
    $tracking = ShipmentTracking::from([
        ...array_map(static fn (): string => '', TrackingFixtures::response()),
        'Parcels' => [[
            ...array_map(static fn (): string => '', TrackingFixtures::response()['Parcels'][0]),
            'IdentCode' => TrackingFixtures::PARCEL,
            'ParcelEvents' => [[...$event, 'EventTimestamp' => '2026-12-10T10:56:40']],
        ]],
    ]);

    $values = [
        ...get_object_vars($tracking),
        ...get_object_vars($tracking->Parcels[0]),
        ...get_object_vars($tracking->Parcels[0]->ParcelEvents[0]),
    ];
    unset($values['Parcels'], $values['IdentCode'], $values['ParcelEvents'], $values['EventTimestamp']);

    expect(array_filter($values, static fn (mixed $value): bool => $value !== null && $value !== []))->toBe([])
        ->and($tracking->Parcels[0]->IconDescriptionList)->toBe([]);
});

it('reads a timestamp without an offset in the configured time zone', function (): void {
    config()->set('post-plc.timezone', 'America/New_York');

    expect(ShipmentTracking::from(TrackingFixtures::response())->Parcels[0]->ParcelEvents[0]->EventTimestamp->format(DATE_ATOM))
        ->toBe('2026-12-10T10:56:40-05:00');
});

it('keeps the offset of a timestamp that has one', function (string $timestamp, string $expected): void {
    $event = ShipmentTracking::from(TrackingFixtures::responseWithEvent(['EventTimestamp' => $timestamp]))->Parcels[0]->ParcelEvents[0];

    expect($event->EventTimestamp->format('Y-m-d\TH:i:s.uP'))->toBe($expected);
})->with([
    'the documented format' => ['2017-12-13T09:33:20.1346836+01:00', '2017-12-13T09:33:20.134683+01:00'],
    'UTC' => ['2026-12-10T10:56:40Z', '2026-12-10T10:56:40.000000+00:00'],
    'another offset' => ['2026-12-10T10:56:40-05:00', '2026-12-10T10:56:40.000000-05:00'],
]);

it('reads every parcel of a shipment and finds one by its IdentCode', function (): void {
    $tracking = ShipmentTracking::from(TrackingFixtures::multiParcelResponse());

    expect($tracking->Parcels)->toHaveCount(2)
        ->and($tracking->parcel(TrackingFixtures::PARCEL))->toBe($tracking->Parcels[0])
        ->and($tracking->parcel(TrackingFixtures::SECOND_PARCEL))->toBe($tracking->Parcels[1])
        ->and($tracking->parcel(TrackingFixtures::SECOND_PARCEL)?->Weight)->toBe(1.5)
        ->and($tracking->parcel('1012345500000000000099'))->toBeNull();
});

it('sorts events by their moment, oldest first', function (): void {
    $event = TrackingFixtures::response()['Parcels'][0]['ParcelEvents'][0];
    $parcel = ShipmentTracking::from(TrackingFixtures::responseWithParcel(['ParcelEvents' => [
        [...$event, 'ParcelEventReasonCode' => 'third', 'EventTimestamp' => '2026-12-10T12:00:00'],
        [...$event, 'ParcelEventReasonCode' => 'first', 'EventTimestamp' => '2026-12-10T09:30:00Z'],
        [...$event, 'ParcelEventReasonCode' => 'second', 'EventTimestamp' => '2026-12-10T11:00:00'],
    ]]))->Parcels[0];

    expect(array_column($parcel->ParcelEvents, 'ParcelEventReasonCode'))->toBe(['first', 'second', 'third'])
        ->and($parcel->latestEvent()?->ParcelEventReasonCode)->toBe('third');
});

it('sorts the steps by IconOrder and keeps IconDescriptionList as received', function (): void {
    $parcel = ShipmentTracking::from(TrackingFixtures::responseWithParcel(['IconDescriptionList' => [
        ['IconCode' => 'ZU', 'IconStatus' => false, 'IconOrder' => 4],
        ['IconCode' => 'IZ', 'IconStatus' => true, 'IconOrder' => 3],
        ['IconCode' => 'AN', 'IconStatus' => true, 'IconOrder' => 1],
    ]]))->Parcels[0];

    expect(array_column($parcel->steps(), 'IconCode'))->toBe(['AN', 'IZ', 'ZU'])
        ->and(array_column($parcel->IconDescriptionList, 'IconCode'))->toBe(['ZU', 'IZ', 'AN'])
        ->and($parcel->reachedStep()?->IconCode)->toBe('IZ');
});

it('has no latest event and no reached step for a parcel without them', function (?array $empty): void {
    $parcel = ShipmentTracking::from(TrackingFixtures::responseWithParcel(['IconDescriptionList' => $empty, 'ParcelEvents' => $empty]))->Parcels[0];

    expect($parcel->latestEvent())->toBeNull()
        ->and($parcel->steps())->toBe([])
        ->and($parcel->reachedStep())->toBeNull();
})->with(['empty lists' => [[]], 'null' => [null]]);

it('reads the same shipment back from toArray()', function (array $response): void {
    config()->set('data.date_format', 'Y-m-d');
    $tracking = ShipmentTracking::from($response);

    $values = $tracking->toArray();
    $read = ShipmentTracking::from(json_decode((string) json_encode($values), true));

    // toArray() on both, because it leaves a transformation context on the objects that toEqual() compares.
    expect($read->toArray())->toBe($values)
        ->and($read)->toEqual($tracking)
        ->and($read->Parcels[0]->ParcelEvents[0]->EventTimestamp->getTimezone()->getName())
        ->toBe($tracking->Parcels[0]->ParcelEvents[0]->EventTimestamp->getTimezone()->getName());
})->with([
    'the recorded response' => [fn (): array => TrackingFixtures::response()],
    'two parcels' => [fn (): array => TrackingFixtures::multiParcelResponse()],
    'a timestamp with a fraction and an offset' => [fn (): array => TrackingFixtures::responseWithEvent(['EventTimestamp' => '2026-12-10T10:56:40.25-05:00'])],
    'the second 02:30 when summer time ends' => [fn (): array => TrackingFixtures::responseWithEvent(['EventTimestamp' => '2026-10-25T02:30:00+01:00'])],
]);
