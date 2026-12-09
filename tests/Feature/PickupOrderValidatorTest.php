<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\AddressRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\PickupDateTimeWindowRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\PickupOrderRow;
use AlexanderPoellmann\LaravelPostPlc\Enums\PickupLocationTypes;
use AlexanderPoellmann\LaravelPostPlc\Enums\SecurePickupLocationTypes;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\ShipmentFixtures;
use AlexanderPoellmann\LaravelPostPlc\Validation\PickupOrderValidator;

beforeEach(function (): void {
    $this->order = [
        'PickupAddress' => ShipmentFixtures::address(),
        'PickupDateTimeWindow' => new PickupDateTimeWindowRow('2026-09-28T00:00:00', '07:00:00', '17:00:00'),
        'NumberOfPackages' => 1,
        'PickupLocationType' => PickupLocationTypes::PersonalHandover,
        'ContactPersonName' => 'Maxi Muster',
        'AcceptTermsAndConditions' => true,
    ];
});

it('accepts any positive package count without an upper limit (SN#10090)', function (int $packages): void {
    $order = PickupOrderRow::from(array_replace($this->order, ['NumberOfPackages' => $packages]));

    expect(app(PickupOrderValidator::class)->validate($order)->errors())->toBe([]);
})->with(['SN#10090 one' => [1], 'SN#10090 six' => [6], 'SN#10090 a thousand' => [1000]]);

it('accepts shipment numbers instead of a package count', function (): void {
    $order = PickupOrderRow::from(array_replace($this->order, ['NumberOfPackages' => null, 'ShipmentNumberList' => ['SBX-0001', 'SBX-0002']]));

    expect(app(PickupOrderValidator::class)->validate($order)->errors())->toBe([]);
});

it('accepts pickup references of 100 characters', function (string $field): void {
    $order = PickupOrderRow::from(array_replace($this->order, [$field => str_repeat('a', 100)]));

    expect(app(PickupOrderValidator::class)->validate($order)->errors())->toBe([]);
})->with(['pickup.reference_too_long Reference1' => ['Reference1'], 'pickup.reference_too_long Reference2' => ['Reference2']]);

it('validates the pickup address using the same rules as shipments', function (): void {
    $address = AddressRow::from(array_replace(
        ShipmentFixtures::address()->toArray(),
        ['PostalCode' => '', 'Email' => 'invalid'],
    ));
    $order = PickupOrderRow::from(array_replace($this->order, ['PickupAddress' => $address]));

    $errors = app(PickupOrderValidator::class)->validate($order)->errors();

    expect(array_map(fn ($error) => [$error->code, $error->path], $errors))->toBe([
        ['address.required', 'PickupAddress.PostalCode'],
        ['address.email', 'PickupAddress.Email'],
    ]);
});

it('reports each invalid pickup field independently', function (array $changes, string $code, string $path): void {
    $order = PickupOrderRow::from(array_replace($this->order, $changes));

    $errors = app(PickupOrderValidator::class)->validate($order)->errors();

    expect($errors)->toHaveCount(1)
        ->and($errors[0]->code)->toBe($code)
        ->and($errors[0]->path)->toBe($path);
})->with([
    'SN#10090 no packages' => [['NumberOfPackages' => 0], '10090', 'NumberOfPackages'],
    'SN#10090 negative packages' => [['NumberOfPackages' => -1], '10090', 'NumberOfPackages'],
    'SN#10090 empty shipment number' => [['ShipmentNumberList' => ['SBX-0001', ' ']], '10090', 'ShipmentNumberList.1'],
    'SN#10093 missing secure location' => [['PickupLocationType' => PickupLocationTypes::Secure], '10093', 'SecurePickupLocationType'],
    'SN#10093 secure location with personal handover' => [['SecurePickupLocationType' => SecurePickupLocationTypes::Other, 'OtherSecurePickupLocation' => 'Garage'], '10093', 'SecurePickupLocationType'],
    'SN#10094 missing location description' => [['PickupLocationType' => PickupLocationTypes::Secure, 'SecurePickupLocationType' => SecurePickupLocationTypes::Other], '10094', 'OtherSecurePickupLocation'],
    'SN#10096 terms not accepted' => [['AcceptTermsAndConditions' => false], '10096', 'AcceptTermsAndConditions'],
    'pickup.contact_required blank contact' => [['ContactPersonName' => ' '], 'pickup.contact_required', 'ContactPersonName'],
    'pickup.reference_too_long first reference of 101 characters' => [['Reference1' => str_repeat('a', 101)], 'pickup.reference_too_long', 'Reference1'],
    'pickup.reference_too_long second reference of 101 characters' => [['Reference2' => str_repeat('a', 101)], 'pickup.reference_too_long', 'Reference2'],
    'SN#10089 missing TimeFrom' => [['PickupDateTimeWindow' => new PickupDateTimeWindowRow('2026-09-28T00:00:00', null, '17:00:00')], '10089', 'PickupDateTimeWindow.TimeFrom'],
    'SN#10089 missing TimeTo' => [['PickupDateTimeWindow' => new PickupDateTimeWindowRow('2026-09-28T00:00:00', '07:00:00', null)], '10089', 'PickupDateTimeWindow.TimeTo'],
    'SN#10089 blank TimeFrom' => [['PickupDateTimeWindow' => new PickupDateTimeWindowRow('2026-09-28T00:00:00', ' ', '17:00:00')], '10089', 'PickupDateTimeWindow.TimeFrom'],
]);

it('reports a pickup date that is not in the PLC date format (SN#10089)', function (string $date): void {
    $order = PickupOrderRow::from(array_replace($this->order, [
        'PickupDateTimeWindow' => ['Date' => $date, 'TimeFrom' => '07:00:00', 'TimeTo' => '17:00:00'],
    ]));

    $errors = app(PickupOrderValidator::class)->validate($order)->errors();

    expect($order->PickupDateTimeWindow->Date)->toBe($date)
        ->and(array_map(fn ($error) => [$error->code, $error->path], $errors))->toBe([
            ['10089', 'PickupDateTimeWindow.Date'],
        ]);
})->with([
    'SN#10089 dotted date' => ['31.01.2025'],
    'SN#10089 word' => ['tomorrow'],
    'SN#10089 impossible date' => ['2025-02-30'],
    'SN#10089 empty date' => [''],
]);

it('reports every unfilled field of the pickup time window on its own path (SN#10089)', function (): void {
    $order = PickupOrderRow::from(array_replace($this->order, [
        'PickupDateTimeWindow' => new PickupDateTimeWindowRow('', null, ' '),
    ]));

    $errors = app(PickupOrderValidator::class)->validate($order)->errors();

    expect(array_map(fn ($error) => [$error->code, $error->path], $errors))->toBe([
        ['10089', 'PickupDateTimeWindow.Date'],
        ['10089', 'PickupDateTimeWindow.TimeFrom'],
        ['10089', 'PickupDateTimeWindow.TimeTo'],
    ]);
});

it('accepts a pickup date given as DateTimeInterface', function (): void {
    $order = PickupOrderRow::from(array_replace($this->order, [
        'PickupDateTimeWindow' => ['Date' => new DateTimeImmutable('2026-09-28 00:00:00', new DateTimeZone('Europe/Vienna')), 'TimeFrom' => '07:00:00', 'TimeTo' => '17:00:00'],
    ]));

    expect($order->PickupDateTimeWindow->Date)->toBe('2026-09-28T00:00:00')
        ->and(app(PickupOrderValidator::class)->validate($order)->errors())->toBe([]);
});
