<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Classes\Address;
use AlexanderPoellmann\LaravelPostPlc\Classes\Collo;
use AlexanderPoellmann\LaravelPostPlc\Classes\Shipment;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\AddressRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ColloArticleRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ColloCodeRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ColloRow;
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
use AlexanderPoellmann\LaravelPostPlc\Validation\ValidationResult;
use AlexanderPoellmann\LaravelPostPlc\ValueObjects\ProductCode;

it('reports a product that GetAllowedServicesForCountry does not return (SN#10056)', function (): void {
    $shipment = (new Shipment)->using(PostProductCodes::PaketOesterreich)
        ->to(ShipmentFixtures::address())->get();

    $result = app(ShipmentValidator::class)->validate($shipment, AllowedServices::fromResponse([]));

    expect($result->errors())->toHaveCount(1)
        ->and($result->errors()[0]->code)->toBe('10056')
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

it('rejects deterministic domestic products for foreign destinations (SN#10056)', function (): void {
    $shipment = (new Shipment)
        ->using(PostProductCodes::PaketOesterreich)
        ->to(ShipmentFixtures::address('DE'))
        ->get();

    expect(app(ShipmentValidator::class)->validate($shipment)->has('10056'))->toBeTrue();
});

it('can validate product and feature availability against live allowed-services data (SN#10081)', function (): void {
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

it('requires contact data for preferred pickup stations (SN#10032)', function (): void {
    $shipment = (new Shipment)
        ->using(PostProductCodes::PaketOesterreich)
        ->to(ShipmentFixtures::address('AT'))
        ->withFeatures([FeatureRow::preferredPickupStation('123')])
        ->get();

    expect(app(ShipmentValidator::class)->validate($shipment)->has('10032'))->toBeTrue();
});

it('rejects incompatible station features (SN#10051, SN#10052)', function (): void {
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

it('requires both phone and email for Next Day (SN#10070)', function (): void {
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

it('validates customs contacts, articles and HS tariff numbers (SN#10074, SN#10075, SN#10079)', function (): void {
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

    expect(array_map(fn ($error) => [$error->code, $error->path], $result->errors()))->toBe([
        ['10074', 'OUShipperAddress'],
        ['10075', 'OURecipientAddress'],
        ['10079', 'ColloList.0.ColloArticleList.0.HSTariffNumber'],
    ]);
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

it('requires a single customs currency across all goods articles (SN#10077)', function (): void {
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
        ->shippingWindow('tomorrow', '31.01.2025')
        ->shipmentDocuments([
            ['DocumentID' => DocumentTypes::Invoice, 'Quantity' => 1, 'DocumentDate' => '2025-01-31T13:00:00'],
            ['DocumentID' => DocumentTypes::Invoice, 'Quantity' => 1, 'DocumentDate' => '2025-02-30'],
            new ShipmentDocumentEntry(DocumentID: DocumentTypes::Invoice, Quantity: 1, DocumentDate: '2025-01-31 13:00:00'),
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
        ->shippingWindow('2025-01-31 08:00', new DateTimeImmutable('2025-01-31 16:00:00', new DateTimeZone('Europe/Vienna')))
        ->get();

    expect($shipment->ShippingDateTimeFrom)->toBe('2025-01-31T08:00:00')
        ->and($shipment->ShippingDateTimeTo)->toBe('2025-01-31T16:00:00')
        ->and(app(ShipmentValidator::class)->validate($shipment)->errors())->toBe([]);
});

it('rejects a shipping window that ends before it starts', function (): void {
    $shipment = (new Shipment)
        ->using(PostProductCodes::PaketOesterreich)
        ->from(ShipmentFixtures::address('AT'))
        ->to(ShipmentFixtures::address('AT'))
        ->shippingWindow('2025-01-31T16:00:00', '2025-01-31T08:00:00')
        ->get();

    $errors = app(ShipmentValidator::class)->validate($shipment)->errors();

    expect(array_map(fn ($error) => [$error->code, $error->path], $errors))->toBe([
        ['shipment.shipping_window', 'ShippingDateTimeTo'],
    ]);
});

it('requires a start when the shipping window has an end', function (): void {
    $shipment = (new Shipment)
        ->using(PostProductCodes::PaketOesterreich)
        ->from(ShipmentFixtures::address('AT'))
        ->to(ShipmentFixtures::address('AT'))
        ->shippingWindow(null, '2025-01-31T08:00:00')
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

it('reports a blank ArticleName of a customs article', function (): void {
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

it('accepts the services added to the PLC mapping file with their values', function (FeatureRow $feature): void {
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
    'Anonymisiertes Label' => [FeatureRow::make(Features::AnonymizedLabel)],
    'Verzollung PDDP im DL' => [FeatureRow::make(Features::CustomsClearancePddp)],
    'Umleitungssperre Poststation' => [FeatureRow::make(Features::PickupStationRedirectionBlock)],
]);

it('limits Value5 to 50 characters like the other values (feature.value_too_long)', function (int $length, array $errors): void {
    $shipment = (new Shipment)
        ->using(PostProductCodes::PaketOesterreich)
        ->to(ShipmentFixtures::address('AT'))
        ->withFeatures([FeatureRow::make(Features::Fragile, value5: str_repeat('1', $length))])
        ->get();

    expect(validatorErrors(app(ShipmentValidator::class)->validate($shipment)))->toBe($errors);
})->with([
    'feature.value_too_long 50 characters' => [50, []],
    'feature.value_too_long 51 characters' => [51, [['feature.value_too_long', 'FeatureList.0.Value5']]],
]);

/** @return list<array{string, string}> the code and path of every error, in order */
function validatorErrors(ValidationResult $result): array
{
    return array_map(fn ($error): array => [$error->code, $error->path], $result->errors());
}

/** A domestic recipient with the given contact data. */
function recipientWithContact(?string $phone, ?string $email): AddressRow
{
    $address = (new Address)
        ->name('Example GmbH')
        ->street('Main Street 1')
        ->postCode('1010')
        ->city('Example City')
        ->countryCode('AT');

    if ($phone !== null) {
        $address->phone($phone);
    }

    if ($email !== null) {
        $address->email($email);
    }

    return $address->get();
}

/**
 * @param  list<FeatureRow>  $features
 * @param  list<ColloRow>|null  $parcels
 */
function validateDomestic(
    array $features = [],
    ?AddressRow $recipient = null,
    PostProductCodes $product = PostProductCodes::PaketOesterreich,
    ?array $parcels = null,
): ValidationResult {
    $shipment = (new Shipment)
        ->using($product)
        ->to($recipient ?? ShipmentFixtures::address('AT', true));

    if ($features !== []) {
        $shipment->withFeatures($features);
    }

    if ($parcels !== null) {
        $shipment->parcels($parcels);
    }

    return app(ShipmentValidator::class)->validate($shipment->get());
}

it('reports the customs contacts of sender and recipient with the PLC error codes', function (bool $senderContact, bool $recipientContact, array $errors): void {
    $shipment = (new Shipment)
        ->using(PostProductCodes::PaketPremiumInternational)
        ->from(ShipmentFixtures::address('AT', $senderContact))
        ->to(ShipmentFixtures::address('CH', $recipientContact))
        ->parcels([(new Collo)->weight(0.3)->articles([
            ColloArticleRow::goods('T-Shirt', 1, Units::Stueck, '610910', 'AT', 20, 'EUR', 0.2),
        ])->get()])
        ->get();

    expect(validatorErrors(app(ShipmentValidator::class)->validate($shipment)))->toBe($errors);
})->with([
    'SN#10074 sender without phone or email' => [false, true, [['10074', 'OUShipperAddress']]],
    'SN#10075 recipient without phone or email' => [true, false, [['10075', 'OURecipientAddress']]],
    'both with contact data' => [true, true, []],
]);

it('requires a customs article value greater than zero', function (?float $value, array $errors): void {
    $article = new ColloArticleRow(
        ArticleNumber: null,
        ArticleName: 'T-Shirt',
        Quantity: 1,
        UnitID: Units::Stueck,
        HSTariffNumber: '610910',
        CountryOfOriginID: 'AT',
        ValueOfGoodsPerUnit: $value,
        CurrencyID: 'EUR',
        ConsumerUnitNetWeight: 0.2,
        CustomsOptionID: CustomsOptions::VerkaufVonWaren,
    );
    $shipment = (new Shipment)
        ->using(PostProductCodes::PaketPremiumInternational)
        ->from(ShipmentFixtures::address('AT', true))
        ->to(ShipmentFixtures::address('CH', true))
        ->parcels([(new Collo)->weight(0.3)->articles([$article])->get()])
        ->get();

    expect(validatorErrors(app(ShipmentValidator::class)->validate($shipment)))->toBe($errors);
})->with([
    'SN#10097 just above zero' => [0.01, []],
    'SN#10097 zero' => [0.0, [['10097', 'ColloList.0.ColloArticleList.0.ValueOfGoodsPerUnit']]],
    'SN#10097 negative' => [-1.0, [['10097', 'ColloList.0.ColloArticleList.0.ValueOfGoodsPerUnit']]],
    'SN#10076 missing' => [null, [['10076', 'ColloList.0.ColloArticleList.0.ValueOfGoodsPerUnit']]],
]);

it('checks the cash on delivery amount (SN#10038)', function (Features $feature, ?string $amount, ?string $currency, array $errors): void {
    $result = validateDomestic([
        FeatureRow::make($feature, $amount, $currency, 'AT611904300234573201|TESTATWWXXX|Example GmbH', 'Order 100'),
    ]);

    expect(validatorErrors($result))->toBe($errors);
})->with([
    '006' => [Features::CashOnDelivery],
    '022' => [Features::CashOnDeliveryInternational],
])->with([
    'SN#10038 at the limit' => ['25000.00', 'EUR', []],
    'SN#10038 just over the limit' => ['25000.01', 'EUR', [['10038', 'FeatureList.0.Value1']]],
    'SN#10038 missing amount' => [null, 'EUR', [['10038', 'FeatureList.0.Value1']]],
    'SN#10038 zero amount' => ['0', 'EUR', [['10038', 'FeatureList.0.Value1']]],
    'SN#10038 amount that is not a number' => ['abc', 'EUR', [['10038', 'FeatureList.0.Value1']]],
    'SN#10038 amount with an exponent' => ['1e3', 'EUR', [['10038', 'FeatureList.0.Value1']]],
    'SN#10038 amount with a leading space' => [' 12', 'EUR', [['10038', 'FeatureList.0.Value1']]],
    'SN#10038 amount with a trailing space' => ['12 ', 'EUR', [['10038', 'FeatureList.0.Value1']]],
    'SN#10038 hexadecimal amount' => ['0x1A', 'EUR', [['10038', 'FeatureList.0.Value1']]],
    'SN#10038 amount with a comma' => ['12,50', 'EUR', [['10038', 'FeatureList.0.Value1']]],
    'SN#10038 amount without leading digit' => ['.50', 'EUR', []],
    'SN#10038 amount with a plus sign' => ['+12.50', 'EUR', []],
    'SN#10038 limit applies to EUR only' => ['30000', 'CHF', []],
    'feature.amount_precision two fraction digits in EUR' => ['10.55', 'EUR', []],
    'feature.amount_precision three fraction digits in EUR' => ['10.555', 'EUR', [['feature.amount_precision', 'FeatureList.0.Value1']]],
    'feature.amount_precision three fraction digits in eur, lower case' => ['10.555', 'eur', [['feature.amount_precision', 'FeatureList.0.Value1']]],
    'feature.amount_precision not checked for another currency' => ['10.555', 'CHF', []],
    'feature.currency_required missing currency' => ['100', null, [['feature.currency_required', 'FeatureList.0.Value2']]],
    'feature.currency_required invalid currency' => ['100', 'EURO', [['feature.currency_required', 'FeatureList.0.Value2']]],
]);

it('checks the value of a value shipment (SN#10039)', function (?string $amount, ?string $currency, array $errors): void {
    expect(validatorErrors(validateDomestic([FeatureRow::make(Features::ValueShipment, $amount, $currency)])))->toBe($errors);
})->with([
    'SN#10039 at the limit' => ['10000.00', 'EUR', []],
    'SN#10039 just over the limit' => ['10000.01', 'EUR', [['10039', 'FeatureList.0.Value1']]],
    'SN#10039 limit applies to EUR only' => ['12000', 'CHF', []],
    'feature.amount_precision two fraction digits in EUR' => ['10.55', 'EUR', []],
    'feature.amount_precision three fraction digits in EUR' => ['10.555', 'EUR', [['feature.amount_precision', 'FeatureList.0.Value1']]],
    'feature.amount_precision over the limit and too precise' => ['10000.001', 'EUR', [['10039', 'FeatureList.0.Value1'], ['feature.amount_precision', 'FeatureList.0.Value1']]],
    'feature.amount_precision not checked for another currency' => ['10.555', 'CHF', []],
    'feature.amount_required missing amount' => [null, 'EUR', [['feature.amount_required', 'FeatureList.0.Value1']]],
    'feature.amount_required zero amount' => ['0', 'EUR', [['feature.amount_required', 'FeatureList.0.Value1']]],
    'feature.currency_required missing currency' => ['100', null, [['feature.currency_required', 'FeatureList.0.Value2']]],
]);

it('requires a positive insurance amount (feature.amount_required)', function (?string $amount, array $errors): void {
    expect(validatorErrors(validateDomestic([FeatureRow::make(Features::AdditionalInsurance, $amount)])))->toBe($errors);
})->with([
    'feature.amount_required positive amount' => ['0.01', []],
    'feature.amount_required missing amount' => [null, [['feature.amount_required', 'FeatureList.0.Value1']]],
    'feature.amount_required negative amount' => ['-5', [['feature.amount_required', 'FeatureList.0.Value1']]],
    'feature.amount_required amount with an exponent' => ['1e3', [['feature.amount_required', 'FeatureList.0.Value1']]],
    'feature.amount_required amount with surrounding spaces' => [' 12 ', [['feature.amount_required', 'FeatureList.0.Value1']]],
    'feature.amount_required empty amount' => ['', [['feature.amount_required', 'FeatureList.0.Value1']]],
]);

it('requires every PostPay value', function (array $values, array $errors): void {
    $feature = FeatureRow::make(Features::PostPay, ...array_replace(
        ['49.90', 'EUR', 'Muster GmbH', 'Order123456', '2025-01-31'],
        $values,
    ));

    expect(validatorErrors(validateDomestic([$feature])))->toBe($errors);
})->with([
    'all values' => [[], []],
    'feature.amount_required missing amount' => [[0 => null], [['feature.amount_required', 'FeatureList.0.Value1']]],
    'feature.amount_required zero amount' => [[0 => '0.00'], [['feature.amount_required', 'FeatureList.0.Value1']]],
    'feature.currency_required missing currency' => [[1 => null], [['feature.currency_required', 'FeatureList.0.Value2']]],
    'feature.currency_required invalid currency' => [[1 => 'EU'], [['feature.currency_required', 'FeatureList.0.Value2']]],
    'feature.value_required missing merchant name' => [[2 => null], [['feature.value_required', 'FeatureList.0.Value3']]],
    'feature.value_required blank order number' => [[3 => ' '], [['feature.value_required', 'FeatureList.0.Value4']]],
    'feature.value_required missing order date' => [[4 => null], [['feature.value_required', 'FeatureList.0.Value5']]],
    'feature.date_format order date with a time' => [[4 => '2025-01-31 00:00:00'], [['feature.date_format', 'FeatureList.0.Value5']]],
    'feature.date_format order date in another format' => [[4 => '31.01.2025'], [['feature.date_format', 'FeatureList.0.Value5']]],
    'feature.date_format order date that does not exist' => [[4 => '2025-02-30'], [['feature.date_format', 'FeatureList.0.Value5']]],
    'feature.value_too_long merchant name of 51 characters' => [[2 => str_repeat('M', 51)], [['feature.value_too_long', 'FeatureList.0.Value3']]],
    'feature.value_too_long merchant name of 50 characters' => [[2 => str_repeat('M', 50)], []],
]);

it('requires the locker ID of Direkt Zustellung (feature.value_required)', function (?string $lockerId, array $errors): void {
    expect(validatorErrors(validateDomestic([FeatureRow::make(Features::DirectDelivery, $lockerId)])))->toBe($errors);
})->with([
    'feature.value_required with a locker ID' => ['LOCKER-0001', []],
    'feature.value_required missing locker ID' => [null, [['feature.value_required', 'FeatureList.0.Value1']]],
    'feature.value_required blank locker ID' => ['', [['feature.value_required', 'FeatureList.0.Value1']]],
]);

it('requires a preferred day for a preferred time window', function (array $features, array $errors): void {
    expect(validatorErrors(validateDomestic($features)))->toBe($errors);
})->with([
    'SN#10048 time window with day' => [fn (): array => [FeatureRow::preferredTimeWindow('09:00-12:00'), FeatureRow::preferredDay()], []],
    'SN#10048 time window without day' => [fn (): array => [FeatureRow::preferredTimeWindow('09:00-12:00')], [['10048', 'FeatureList']]],
    'SN#10048 day without time window' => [fn (): array => [FeatureRow::preferredDay()], []],
]);

it('requires phone and email of the recipient for Same Day with Fresh', function (array $features, ?string $phone, ?string $email, array $errors): void {
    $result = validateDomestic($features, recipientWithContact($phone, $email), PostProductCodes::SameDay);

    expect(validatorErrors($result))->toBe($errors);
})->with([
    'SN#10071 phone and email' => [fn (): array => [FeatureRow::make(Features::Fresh)], '+431234567', 'shipping@example.com', []],
    'SN#10071 phone only' => [fn (): array => [FeatureRow::make(Features::Fresh)], '+431234567', null, [['10071', 'OURecipientAddress']]],
    'SN#10071 email only' => [fn (): array => [FeatureRow::make(Features::Fresh)], null, 'shipping@example.com', [['10071', 'OURecipientAddress']]],
    'SN#10071 not without Fresh' => [[], null, null, []],
]);

it('allows Wertpaket Premium one parcel', function (int $parcels, array $errors): void {
    $result = validateDomestic(
        product: PostProductCodes::WertpaketPremium,
        parcels: array_map(fn (): ColloRow => (new Collo)->weight(1)->get(), range(1, $parcels)),
    );

    expect(validatorErrors($result))->toBe($errors);

    if ($errors !== []) {
        expect($result->errors()[0]->message)->toBe('The number of parcels of Wertpaket Premium (97) may not exceed 1.');
    }
})->with([
    'SN#10098 one parcel' => [1, []],
    'SN#10098 two parcels' => [2, [['10098', 'ColloList']]],
]);

it('requires the recipient email for Wertpaket Premium', function (?string $phone, ?string $email, array $errors): void {
    $result = validateDomestic(recipient: recipientWithContact($phone, $email), product: PostProductCodes::WertpaketPremium);

    expect(validatorErrors($result))->toBe($errors);
})->with([
    'SN#10099 with email' => [null, 'shipping@example.com', []],
    'SN#10099 phone only' => ['+431234567', null, [['10099', 'OURecipientAddress.Email']]],
    'SN#10099 without contact' => [null, null, [['10099', 'OURecipientAddress.Email']]],
]);

it('requires a Code for every collo code of a request (SN#10008)', function (?string $code, array $errors): void {
    $result = validateDomestic(parcels: [(new Collo)->weight(1)->codes([new ColloCodeRow($code, 213)])->get()]);

    expect(validatorErrors($result))->toBe($errors);
})->with([
    'SN#10008 with a code' => ['1000000000000000000001', []],
    'SN#10008 null code' => [null, [['10008', 'ColloList.0.ColloCodeList.0.Code']]],
    'SN#10008 empty code' => ['', [['10008', 'ColloList.0.ColloCodeList.0.Code']]],
    'collo.code_too_long 50 characters' => [str_repeat('1', 50), []],
    'collo.code_too_long 51 characters' => [str_repeat('1', 51), [['collo.code_too_long', 'ColloList.0.ColloCodeList.0.Code']]],
]);

it('requires the recipient\'s phone or email for a preferred branch', function (?string $phone, ?string $email, array $errors): void {
    expect(validatorErrors(validateDomestic([FeatureRow::preferredPickupBranch('123')], recipientWithContact($phone, $email))))->toBe($errors);
})->with([
    'SN#10030 phone only' => ['+431234567', null, []],
    'SN#10030 email only' => [null, 'shipping@example.com', []],
    'SN#10030 without contact' => [null, null, [['10030', 'OURecipientAddress']]],
]);

it('requires IBAN, BIC and holder for cash on delivery', function (string $account, array $errors): void {
    expect(validatorErrors(validateDomestic([FeatureRow::make(Features::CashOnDelivery, '100', 'EUR', $account, 'Order 100')])))->toBe($errors);
})->with([
    'SN#10037 three parts' => ['AT611904300234573201|TESTATWWXXX|Example GmbH', []],
    'SN#10037 two parts' => ['AT611904300234573201|TESTATWWXXX', [['10037', 'FeatureList.0.Value3']]],
    'SN#10037 empty part' => ['AT611904300234573201||Example GmbH', [['10037', 'FeatureList.0.Value3']]],
]);

it('requires the sender or the recipient in Austria', function (string $origin, string $destination, array $errors): void {
    $shipment = (new Shipment)
        ->using(ProductCode::from('99'))
        ->from(ShipmentFixtures::address($origin, true))
        ->to(ShipmentFixtures::address($destination, true))
        ->get();

    expect(validatorErrors(app(ShipmentValidator::class)->validate($shipment)))->toBe($errors);
})->with([
    'SN#10044 from Austria' => ['AT', 'DE', []],
    'SN#10044 to Austria' => ['DE', 'AT', []],
    'SN#10044 neither in Austria' => ['DE', 'FR', [['10044', 'OUShipperAddress']]],
]);
