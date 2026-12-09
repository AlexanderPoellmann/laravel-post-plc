<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Classes\Address;
use AlexanderPoellmann\LaravelPostPlc\Classes\Collo;
use AlexanderPoellmann\LaravelPostPlc\Classes\Shipment;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\FeatureRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\PickupDateTimeWindowRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ShipmentRow;
use AlexanderPoellmann\LaravelPostPlc\Enums\DocumentTypes;
use AlexanderPoellmann\LaravelPostPlc\Enums\LabelSizes;
use AlexanderPoellmann\LaravelPostPlc\Enums\PaperLayouts;
use AlexanderPoellmann\LaravelPostPlc\Enums\PostProductCodes;
use AlexanderPoellmann\LaravelPostPlc\Enums\PrinterEncoding;
use AlexanderPoellmann\LaravelPostPlc\Enums\PrinterLanguages;
use AlexanderPoellmann\LaravelPostPlc\Enums\ReturnOptions;
use AlexanderPoellmann\LaravelPostPlc\Enums\ReturnPaths;
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\LaravelPostPlc;
use AlexanderPoellmann\LaravelPostPlc\Support\PayloadNormalizer;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\ShipmentFixtures;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\CapturingSoapClient;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\PlcSoapFake;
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

it('sends the return option as ReturnOptionID and the return route as ReturnModeID', function (Closure $build, array $expected): void {
    $row = $build((new Shipment)->using(PostProductCodes::PaketPremiumInternational)->to(ShipmentFixtures::address('DE')))->get();
    $payload = PayloadNormalizer::request($row);

    expect(array_intersect_key($payload, array_flip(['ReturnModeID', 'ReturnOptionID', 'ReturnDays'])))->toBe($expected);
})->with([
    'option only' => [fn (Shipment $shipment): Shipment => $shipment->returnMode(ReturnOptions::Instant), ['ReturnOptionID' => 1]],
    'option with days' => [fn (Shipment $shipment): Shipment => $shipment->returnMode(ReturnOptions::AfterDays, 5), ['ReturnDays' => 5, 'ReturnOptionID' => 2]],
    'route only' => [fn (Shipment $shipment): Shipment => $shipment->returnPath(ReturnPaths::Air), ['ReturnModeID' => 2]],
    'option and route' => [fn (Shipment $shipment): Shipment => $shipment->returnMode(ReturnOptions::Instant)->returnPath(ReturnPaths::Air), ['ReturnModeID' => 2, 'ReturnOptionID' => 1]],
]);

it('sends the return fields as the sandbox request Post showed as "auf dem Luftweg" and "Sofort zurück zum Absender"', function (): void {
    // Post's GUI showed sandbox request 07 (ReturnModeID 2, ReturnOptionID 1, ReturnDays 5)
    // with the route "auf dem Luftweg" and the option "Sofort zurück zum Absender".
    config()->set('post-plc.identifier', 'PLC-Sandbox');
    $client = PlcSoapFake::install()->respondWithEmptyResponse('ImportShipment');

    $shipment = (new Shipment)
        ->using(PostProductCodes::PaketPremiumInternational)
        ->withPrinter(PrinterLanguages::PDF, LabelSizes::LONG, PaperLayouts::A5, PrinterEncoding::UTF)
        ->withNumber('SBX-20261209-07')
        ->from((new Address)->name('Musterfirma GmbH')->street('Musterstraße 1')->postCode('1010')->city('Wien')->countryCode('AT')
            ->phone('+43 1 0000000')->email('versand@example.com')->get())
        ->to((new Address)->name('Erika Musterfrau')->street('Beispielweg 3')->postCode('10115')->city('Berlin')->countryCode('DE')
            ->phone('+49 30 0000000')->email('erika@example.com')->get())
        ->parcels([(new Collo)->weight(1.2)->get()])
        ->returnMode(ReturnOptions::Instant, 5)
        ->returnPath(ReturnPaths::Air)
        ->get();

    app(LaravelPostPlc::class)->request(ServiceMethods::ImportShipment, $shipment, true);

    $fixture = new DOMDocument;
    $fixture->load(CapturingSoapClient::fixtures().'/sandbox/07-ImportShipment-de-return-fields.request.xml');
    $expected = $fixture->getElementsByTagNameNS('http://post.ondot.at', 'ImportShipment')->item(0);
    $sent = $client->lastRequestBody()->documentElement;

    expect($expected)->not->toBeNull()
        ->and($sent?->C14N(exclusive: true))->toBe($expected?->C14N(exclusive: true));
});
