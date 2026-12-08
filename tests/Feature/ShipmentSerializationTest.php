<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Classes\Address;
use AlexanderPoellmann\LaravelPostPlc\Classes\Shipment;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\FeatureRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\PickupDateTimeWindowRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ShipmentRow;
use AlexanderPoellmann\LaravelPostPlc\Enums\DocumentTypes;
use AlexanderPoellmann\LaravelPostPlc\Enums\LabelSizes;
use AlexanderPoellmann\LaravelPostPlc\Enums\PaperLayouts;
use AlexanderPoellmann\LaravelPostPlc\Enums\PostProductCodes;
use AlexanderPoellmann\LaravelPostPlc\Support\PayloadNormalizer;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\ShipmentFixtures;
use Spatie\LaravelData\DataCollection;

it('serializes data collections nested directly in array requests', function (): void {
    $features = new DataCollection(FeatureRow::class, [FeatureRow::fragile()]);

    expect(PayloadNormalizer::request(['FeatureList' => $features]))
        ->toBe(['FeatureList' => [['ThirdPartyID' => '004']]]);
});

it('serializes Post Express Austria with code 01 and PLC printer defaults', function (): void {
    $recipient = (new Address)
        ->name('Recipient')
        ->street('Rochusmarkt 1')
        ->postCode('1030')
        ->city('Wien')
        ->countryCode('AT')
        ->get();

    $shipment = (new Shipment)
        ->withPrinter()
        ->using(PostProductCodes::PostExpressOesterreich)
        ->to($recipient)
        ->get();

    $array = $shipment->toArray();

    expect($array['DeliveryServiceThirdPartyID'])->toBe('01')
        ->and($shipment->PrinterObject?->LabelFormatID)->toBe(LabelSizes::LONG)
        ->and($shipment->PrinterObject?->PaperLayoutID)->toBe(PaperLayouts::A5T);
});

it('normalises dates from raw arrays the same way as the builder', function (DateTimeInterface|string $from, string $to, DateTimeInterface|string $documentDate, array $expected): void {
    $built = (new Shipment)
        ->using(PostProductCodes::PaketOesterreich)
        ->to(ShipmentFixtures::address())
        ->shippingWindow($from, $to)
        ->shipmentDocuments([['DocumentID' => DocumentTypes::Invoice, 'Quantity' => 1, 'DocumentDate' => $documentDate]])
        ->get();

    $fromArray = ShipmentRow::from([
        ...(new Shipment)->using(PostProductCodes::PaketOesterreich)->to(ShipmentFixtures::address())->toArray(),
        'ShippingDateTimeFrom' => $from,
        'ShippingDateTimeTo' => $to,
        'ShipmentDocumentEntryList' => [['DocumentID' => DocumentTypes::Invoice, 'Quantity' => 1, 'DocumentDate' => $documentDate]],
    ]);

    $wire = fn (ShipmentRow $row): array => [
        PayloadNormalizer::request($row)['ShippingDateTimeFrom'] ?? null,
        PayloadNormalizer::request($row)['ShippingDateTimeTo'] ?? null,
        PayloadNormalizer::request($row)['ShipmentDocumentEntryList'][0]['DocumentDate'] ?? null,
    ];

    expect($wire($built))->toBe($expected)
        ->and($wire($fromArray))->toBe($expected);
})->with([
    'local strings' => ['2026-12-09 08:00', '2026-12-09T16:00:00.5', '2026-12-01', ['2026-12-09T08:00:00', '2026-12-09T16:00:00', '2026-12-01T00:00:00']],
    'DateTimeImmutable and offset strings' => [new DateTimeImmutable('2026-12-09 07:00:00', new DateTimeZone('UTC')), '2026-12-09T15:00:00Z', new DateTimeImmutable('2026-11-30 23:00:00', new DateTimeZone('UTC')), ['2026-12-09T08:00:00', '2026-12-09T16:00:00', '2026-12-01T00:00:00']],
    'invalid strings' => ['tomorrow', '09.12.2026', '2026-02-30', ['tomorrow', '09.12.2026', '2026-02-30']],
]);

it('keeps a pickup date hydrated from a PLC response unchanged', function (): void {
    $window = PickupDateTimeWindowRow::from(['Date' => '2026-12-09T00:00:00', 'TimeFrom' => '08:00', 'TimeTo' => '12:00']);

    expect($window->Date)->toBe('2026-12-09T00:00:00');
});
