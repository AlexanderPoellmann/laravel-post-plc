<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Classes\Address;
use AlexanderPoellmann\LaravelPostPlc\Classes\Collo;
use AlexanderPoellmann\LaravelPostPlc\Classes\Shipment;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ColloArticleRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\FeatureRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ShipmentDocumentEntry;
use AlexanderPoellmann\LaravelPostPlc\Enums\CustomsOptions;
use AlexanderPoellmann\LaravelPostPlc\Enums\DocumentTypes;
use AlexanderPoellmann\LaravelPostPlc\Enums\Features;
use AlexanderPoellmann\LaravelPostPlc\Enums\PostProductCodes;
use AlexanderPoellmann\LaravelPostPlc\Enums\ReturnOptions;
use AlexanderPoellmann\LaravelPostPlc\Enums\ReturnPaths;
use AlexanderPoellmann\LaravelPostPlc\Enums\Units;
use AlexanderPoellmann\LaravelPostPlc\Resolvers\AllowedServices;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\ShipmentFixtures;
use AlexanderPoellmann\LaravelPostPlc\Validation\ShipmentValidator;

it('rejects a product when an explicitly supplied discovery result is empty', function (): void {
    $shipment = (new Shipment)->using(PostProductCodes::PaketOesterreich)
        ->to(ShipmentFixtures::address())->get();

    $result = app(ShipmentValidator::class)->validate($shipment, AllowedServices::fromResponse([]));

    expect($result->errors())->toHaveCount(1)
        ->and($result->errors()[0]->code)->toBe('10055')
        ->and($result->errors()[0]->path)->toBe('DeliveryServiceThirdPartyID');
});

it('accepts a valid domestic shipment', function (): void {
    $shipment = (new Shipment)
        ->using(PostProductCodes::PaketOesterreich)
        ->from(ShipmentFixtures::address('AT'))
        ->to(ShipmentFixtures::address('AT'))
        ->get();

    expect(app(ShipmentValidator::class)->validate($shipment)->isValid())->toBeTrue();
});

it('rejects deterministic domestic products for foreign destinations', function (): void {
    $shipment = (new Shipment)
        ->using(PostProductCodes::PaketOesterreich)
        ->to(ShipmentFixtures::address('DE'))
        ->get();

    expect(app(ShipmentValidator::class)->validate($shipment)->has('10056'))->toBeTrue();
});

it('can validate product and feature availability against live allowed-services data', function (): void {
    $shipment = (new Shipment)
        ->using(PostProductCodes::PaketOesterreich)
        ->to(ShipmentFixtures::address('AT'))
        ->withFeatures([FeatureRow::fragile()])
        ->get();

    $allowed = AllowedServices::fromResponse([
        'CarrierServiceRow' => [
            'ThirdPartyID' => '10',
            'Contract' => true,
            'OrderID' => 1,
            'FeatureList' => [
                'AdditionalInformationResult' => [
                    ['ThirdPartyID' => '045', 'Name' => 'Personal delivery'],
                ],
            ],
        ],
    ]);

    expect(app(ShipmentValidator::class)->validate($shipment, $allowed)->has('10081'))->toBeTrue();
});

it('requires contact data for preferred pickup stations', function (): void {
    $shipment = (new Shipment)
        ->using(PostProductCodes::PaketOesterreich)
        ->to(ShipmentFixtures::address('AT'))
        ->withFeatures([FeatureRow::preferredPickupStation('123')])
        ->get();

    expect(app(ShipmentValidator::class)->validate($shipment)->has('10032'))->toBeTrue();
});

it('rejects incompatible station features', function (): void {
    $shipment = (new Shipment)
        ->using(PostProductCodes::PaketOesterreich)
        ->to(ShipmentFixtures::address('AT', true))
        ->withFeatures([
            FeatureRow::preferredPickupStation('123'),
            FeatureRow::personalDelivery(),
            FeatureRow::cashOnDelivery(12, 'EUR', 'AT001', 'BIC', 'Acme', 'Order'),
        ])
        ->get();

    $result = app(ShipmentValidator::class)->validate($shipment);

    expect($result->has('10051'))->toBeTrue()
        ->and($result->has('10052'))->toBeTrue();
});

it('applies the Germany branch-key exception', function (): void {
    $shipment = (new Shipment)
        ->using(PostProductCodes::NextDay)
        ->to(ShipmentFixtures::address('DE', true))
        ->withFeatures([FeatureRow::posteRestante('123')])
        ->get();

    expect(app(ShipmentValidator::class)->validate($shipment)->has('feature.germany_branch_key'))->toBeTrue();
});

it('accepts v2 insurance without a currency and German pickup branch keys', function (): void {
    $shipment = (new Shipment)
        ->using(PostProductCodes::NextDay)
        ->to(ShipmentFixtures::address('DE', true))
        ->withFeatures([FeatureRow::additionalInsurance(100), FeatureRow::preferredPickupBranch('123')])
        ->get();

    expect(app(ShipmentValidator::class)->validate($shipment)->isValid())->toBeTrue();
});

it('requires both phone and email for Next Day', function (): void {
    $recipient = (new Address)
        ->name('Recipient')
        ->street('Main Street 1')
        ->postCode('10115')
        ->city('Berlin')
        ->countryCode('DE')
        ->phone('+491234567')
        ->get();

    $shipment = (new Shipment)
        ->using(PostProductCodes::NextDay)
        ->to($recipient)
        ->get();

    expect(app(ShipmentValidator::class)->validate($shipment)->has('10070'))->toBeTrue();
});

it('requires positive weights for PLC products that mandate them', function (): void {
    $shipment = (new Shipment)
        ->using(PostProductCodes::PaketPremiumInternational)
        ->to(ShipmentFixtures::address('DE'))
        ->parcels([(new Collo)->get()])
        ->get();

    expect(app(ShipmentValidator::class)->validate($shipment)->has('shipment.weight_required'))->toBeTrue();
});

it('validates customs contacts, article completeness and HS tariff numbers', function (): void {
    $article = ColloArticleRow::goods(
        description: 'T-Shirt',
        quantity: 1,
        unit: Units::Stueck,
        hsTariffNumber: 'ABC',
        countryOfOrigin: 'AT',
        valuePerUnit: 20,
        currency: 'EUR',
        netWeight: 0.2,
    );

    $shipment = (new Shipment)
        ->using(PostProductCodes::PaketPremiumInternational)
        ->from(ShipmentFixtures::address('AT'))
        ->to(ShipmentFixtures::address('CH'))
        ->parcels([(new Collo)->weight(0.3)->articles([$article])->get()])
        ->get();

    $result = app(ShipmentValidator::class)->validate($shipment);

    expect($result->has('10074'))->toBeTrue()
        ->and($result->has('10075'))->toBeTrue()
        ->and($result->has('10079'))->toBeTrue();
});

it('accepts document-only customs articles without goods-only fields', function (): void {
    $shipment = (new Shipment)
        ->using(PostProductCodes::PaketPremiumInternational)
        ->from(ShipmentFixtures::address('AT', true))
        ->to(ShipmentFixtures::address('CH', true))
        ->parcels([
            (new Collo)->weight(0.2)->articles([
                ColloArticleRow::documents('Contract documents'),
            ])->get(),
        ])
        ->get();

    expect(app(ShipmentValidator::class)->validate($shipment)->isValid())->toBeTrue();
});

it('requires a single customs currency across all goods articles', function (): void {
    $shipment = (new Shipment)
        ->using(PostProductCodes::PaketPremiumInternational)
        ->from(ShipmentFixtures::address('AT', true))
        ->to(ShipmentFixtures::address('CH', true))
        ->parcels([
            (new Collo)->weight(1)->articles([
                ColloArticleRow::goods('One', 1, Units::Stueck, '610910', 'AT', 20, 'EUR', 0.2),
                ColloArticleRow::goods('Two', 1, Units::Stueck, '610910', 'AT', 20, 'CHF', 0.2),
            ])->get(),
        ])
        ->get();

    expect(app(ShipmentValidator::class)->validate($shipment)->has('10077'))->toBeTrue();
});

it('reports dates that are not in the PLC date format', function (): void {
    $shipment = (new Shipment)
        ->using(PostProductCodes::PaketOesterreich)
        ->from(ShipmentFixtures::address('AT'))
        ->to(ShipmentFixtures::address('AT'))
        ->shippingWindow('tomorrow', '09.12.2026')
        ->shipmentDocuments([
            ['DocumentID' => DocumentTypes::Invoice, 'Quantity' => 1, 'DocumentDate' => '2026-12-09T13:00:00'],
            ['DocumentID' => DocumentTypes::Invoice, 'Quantity' => 1, 'DocumentDate' => '2026-02-30'],
            new ShipmentDocumentEntry(DocumentID: DocumentTypes::Invoice, Quantity: 1, DocumentDate: '2026-12-09 13:00:00'),
        ])
        ->get();

    $errors = app(ShipmentValidator::class)->validate($shipment)->errors();

    expect(array_map(fn ($error) => [$error->code, $error->path], $errors))->toBe([
        ['shipment.datetime_format', 'ShipmentDocumentEntryList.1.DocumentDate'],
        ['shipment.datetime_format', 'ShipmentDocumentEntryList.2.DocumentDate'],
        ['shipment.datetime_format', 'ShippingDateTimeFrom'],
        ['shipment.datetime_format', 'ShippingDateTimeTo'],
    ]);
});

it('accepts a shipping window in the PLC date format', function (): void {
    $shipment = (new Shipment)
        ->using(PostProductCodes::PaketOesterreich)
        ->from(ShipmentFixtures::address('AT'))
        ->to(ShipmentFixtures::address('AT'))
        ->shippingWindow('2026-12-09 08:00', new DateTimeImmutable('2026-12-09 16:00:00', new DateTimeZone('Europe/Vienna')))
        ->get();

    expect($shipment->ShippingDateTimeFrom)->toBe('2026-12-09T08:00:00')
        ->and($shipment->ShippingDateTimeTo)->toBe('2026-12-09T16:00:00')
        ->and(app(ShipmentValidator::class)->validate($shipment)->errors())->toBe([]);
});

it('rejects a shipping window that ends before it starts', function (): void {
    $shipment = (new Shipment)
        ->using(PostProductCodes::PaketOesterreich)
        ->from(ShipmentFixtures::address('AT'))
        ->to(ShipmentFixtures::address('AT'))
        ->shippingWindow('2026-12-09T16:00:00', '2026-12-09T08:00:00')
        ->get();

    $errors = app(ShipmentValidator::class)->validate($shipment)->errors();

    expect(array_map(fn ($error) => [$error->code, $error->path], $errors))->toBe([
        ['shipment.shipping_window', 'ShippingDateTimeTo'],
    ]);
});

it('still requires a start when the shipping window has an end', function (): void {
    $shipment = (new Shipment)
        ->using(PostProductCodes::PaketOesterreich)
        ->from(ShipmentFixtures::address('AT'))
        ->to(ShipmentFixtures::address('AT'))
        ->shippingWindow(null, '2026-12-09T08:00:00')
        ->get();

    $errors = app(ShipmentValidator::class)->validate($shipment)->errors();

    expect(array_map(fn ($error) => [$error->code, $error->path], $errors))->toBe([
        ['shipment.shipping_window', 'ShippingDateTimeFrom'],
    ]);
});

it('requires ArticleName and CustomsOptionID on every article of a request', function (string $country): void {
    $article = static fn (?string $name, ?CustomsOptions $option): ColloArticleRow => new ColloArticleRow(
        ArticleNumber: null,
        ArticleName: $name,
        Quantity: 1,
        UnitID: Units::Stueck,
        HSTariffNumber: '610910',
        CountryOfOriginID: 'AT',
        ValueOfGoodsPerUnit: 20.0,
        CurrencyID: 'EUR',
        ConsumerUnitNetWeight: 0.2,
        CustomsOptionID: $option,
    );

    $shipment = (new Shipment)
        ->using($country === 'AT' ? PostProductCodes::PaketOesterreich : PostProductCodes::PaketPremiumInternational)
        ->from(ShipmentFixtures::address('AT', true))
        ->to(ShipmentFixtures::address($country, true))
        ->parcels([
            (new Collo)->weight(1)->articles([
                $article('Complete', CustomsOptions::VerkaufVonWaren),
                $article(null, CustomsOptions::VerkaufVonWaren),
                $article('No customs option', null),
            ])->get(),
        ])
        ->get();

    $errors = array_map(
        static fn ($error): array => [$error->code, $error->path, $error->message],
        array_values(array_filter(app(ShipmentValidator::class)->validate($shipment)->errors(), static fn ($error): bool => $error->code === 'article.required')),
    );

    expect($errors)->toBe([
        ['article.required', 'ColloList.0.ColloArticleList.1.ArticleName', 'ArticleName is required.'],
        ['article.required', 'ColloList.0.ColloArticleList.2.CustomsOptionID', 'CustomsOptionID is required.'],
    ]);
})->with([
    'domestic' => ['AT'],
    'customs' => ['CH'],
]);

it('reports a missing ArticleName of a customs article once', function (): void {
    $shipment = (new Shipment)
        ->using(PostProductCodes::PaketPremiumInternational)
        ->from(ShipmentFixtures::address('AT', true))
        ->to(ShipmentFixtures::address('CH', true))
        ->parcels([
            (new Collo)->weight(1)->articles([
                ColloArticleRow::from(['ArticleName' => null, 'CustomsOptionID' => CustomsOptions::Dokumente->value]),
            ])->get(),
        ])
        ->get();

    $paths = array_map(static fn ($error): string => $error->code.' '.$error->path, app(ShipmentValidator::class)->validate($shipment)->errors());

    expect($paths)->toBe(['article.required ColloList.0.ColloArticleList.0.ArticleName']);
});

it('still reports a blank ArticleName of a customs article', function (): void {
    $shipment = (new Shipment)
        ->using(PostProductCodes::PaketPremiumInternational)
        ->from(ShipmentFixtures::address('AT', true))
        ->to(ShipmentFixtures::address('CH', true))
        ->parcels([(new Collo)->weight(1)->articles([ColloArticleRow::documents(' ')])->get()])
        ->get();

    expect(app(ShipmentValidator::class)->validate($shipment)->has('feature.value_required'))->toBeTrue();
});

it('validates the shared shipment reference', function (?string $reference, array $errors): void {
    $result = app(ShipmentValidator::class)->validateReference($reference);

    expect(array_map(static fn ($error): array => [$error->code, $error->path], $result->errors()))->toBe($errors);
})->with([
    'missing' => [null, [['shipment.reference_required', 'reference']]],
    'empty' => ['', [['shipment.reference_required', 'reference']]],
    'blank' => [" \t ", [['shipment.reference_required', 'reference']]],
    '1 character' => ['A', []],
    '50 characters' => [str_repeat('x', 50), []],
    '50 multibyte characters' => [str_repeat('ü', 50), []],
    '51 characters' => [str_repeat('x', 51), [['shipment.reference_length', 'reference']]],
]);

it('requires ReturnDays for return option AfterDays, sent as ReturnOptionID', function (Closure $build, bool $valid): void {
    $shipment = $build((new Shipment)
        ->using(PostProductCodes::PaketPremiumInternational)
        ->from(ShipmentFixtures::address('AT', true))
        ->to(ShipmentFixtures::address('DE', true))
        ->parcels([(new Collo)->weight(1.2)->get()]))
        ->get();

    $result = app(ShipmentValidator::class)->validate($shipment);

    expect($result->has('shipment.return_days'))->toBe(! $valid)
        ->and($result->isValid())->toBe($valid);
})->with([
    'after days, with days' => [fn (Shipment $shipment): Shipment => $shipment->returnMode(ReturnOptions::AfterDays, 5), true],
    'after days, without days' => [fn (Shipment $shipment): Shipment => $shipment->returnMode(ReturnOptions::AfterDays), false],
    'after days, zero days' => [fn (Shipment $shipment): Shipment => $shipment->returnMode(ReturnOptions::AfterDays, 0), false],
    'immediately, by air' => [fn (Shipment $shipment): Shipment => $shipment->returnMode(ReturnOptions::Instant)->returnPath(ReturnPaths::Air), true],
    'route 2 alone is not option 2' => [fn (Shipment $shipment): Shipment => $shipment->returnPath(ReturnPaths::Air), true],
]);

it('accepts dangerous goods in limited quantity without a value', function (): void {
    $shipment = (new Shipment)
        ->using(PostProductCodes::PaketOesterreich)
        ->to(ShipmentFixtures::address('AT'))
        ->withFeatures([FeatureRow::limitedQuantityDangerousGoods()])
        ->get();

    expect(FeatureRow::limitedQuantityDangerousGoods()->Value1)->toBeNull()
        ->and(app(ShipmentValidator::class)->validate($shipment)->isValid())->toBeTrue();
});

it('accepts the services added to Post\'s mapping file with their values', function (FeatureRow $feature): void {
    $shipment = (new Shipment)
        ->using(PostProductCodes::PaketOesterreich)
        ->to(ShipmentFixtures::address('AT', true))
        ->withFeatures([$feature])
        ->get();

    expect(app(ShipmentValidator::class)->validate($shipment)->errors())->toBe([]);
})->with([
    'PostPay' => [FeatureRow::make(Features::PostPay, '49.90', 'EUR', 'Muster GmbH', 'Order123456', '2025-01-31')],
    'Direkt Zustellung' => [FeatureRow::make(Features::DirectDelivery, 'LOCKER-0001')],
    'Sonntagszustellung' => [FeatureRow::make(Features::SundayDelivery)],
    'Anonymisiertes Label' => [FeatureRow::make(Features::AnonymisedLabel)],
    'Verzollung PDDP im DL' => [FeatureRow::make(Features::CustomsClearancePddp)],
    'Umleitungssperre Poststation' => [FeatureRow::make(Features::PickupStationRedirectionBlock)],
]);

it('limits Value5 to 50 characters like the other values', function (): void {
    $shipment = (new Shipment)
        ->using(PostProductCodes::PaketOesterreich)
        ->to(ShipmentFixtures::address('AT'))
        ->withFeatures([FeatureRow::make(Features::PostPay, '49.90', 'EUR', 'Muster GmbH', 'Order123456', str_repeat('1', 51))])
        ->get();

    $errors = app(ShipmentValidator::class)->validate($shipment)->errors();

    expect($errors)->toHaveCount(1)
        ->and($errors[0]->code)->toBe('feature.value_too_long')
        ->and($errors[0]->path)->toBe('FeatureList.0.Value5');
});
