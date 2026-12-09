<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Enums\BusinessDocumentTypes;
use AlexanderPoellmann\LaravelPostPlc\Enums\CustomsOptions;
use AlexanderPoellmann\LaravelPostPlc\Enums\DocumentTypes;
use AlexanderPoellmann\LaravelPostPlc\Enums\Features;
use AlexanderPoellmann\LaravelPostPlc\Enums\LabelSizes;
use AlexanderPoellmann\LaravelPostPlc\Enums\PaperLayouts;
use AlexanderPoellmann\LaravelPostPlc\Enums\PickupLocationTypes;
use AlexanderPoellmann\LaravelPostPlc\Enums\PostProductCodes;
use AlexanderPoellmann\LaravelPostPlc\Enums\PrinterEncoding;
use AlexanderPoellmann\LaravelPostPlc\Enums\PrinterLanguages;
use AlexanderPoellmann\LaravelPostPlc\Enums\ReturnOptions;
use AlexanderPoellmann\LaravelPostPlc\Enums\ReturnPaths;
use AlexanderPoellmann\LaravelPostPlc\Enums\SecurePickupLocationTypes;
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Enums\Units;
use AlexanderPoellmann\LaravelPostPlc\ValueObjects\FeatureCode;
use AlexanderPoellmann\LaravelPostPlc\ValueObjects\ProductCode;

/**
 * Every case of a backed enum, as value => case name.
 *
 * @param  class-string<BackedEnum>  $enum
 * @return array<string, string>
 */
function catalogOf(string $enum): array
{
    $cases = [];

    foreach ($enum::cases() as $case) {
        $cases[(string) $case->value] = $case->name;
    }

    return $cases;
}

it('has a case for every product in the PLC mapping file, plus Paket Kompakt and the legacy products', function (): void {
    // Code => case, in the order of the product sheet of the PLC mapping file.
    $file = [
        '89' => 'BusinessMailInternational',
        '90' => 'BusinessMailInternationalSelect',
        '49' => 'CombiFreightInternational',
        '47' => 'CombiFreightOesterreich',
        '56' => 'Feldpostpaket',
        '96' => 'Kleinpaket2000',
        '16' => 'Kleinpaket2000Plus',
        '65' => 'NextDay',
        '70' => 'PaketPlusIntOutbound',
        '10' => 'PaketOesterreich',
        '45' => 'PaketPremiumInternational',
        '31' => 'PaketPremiumOesterreichB2B',
        '30' => 'PremiumSelect',
        '46' => 'PostExpressInternational',
        '01' => 'PostExpressOesterreich',
        '28' => 'Retourpaket',
        '63' => 'RetourpaketInternational',
        '04' => 'RetourpaketInternationalAbgabeAusland',
        '64' => 'SameDay',
        '97' => 'WertpaketPremium',
        '15' => 'Zeitfensterzustellung',
    ];

    // Offered by GetAllowedServicesForCountry (AT), not yet in the file.
    $offeredByPlc = ['17' => 'PaketKompakt'];

    $legacy = [
        '14' => 'PremiumLight',
        '12' => 'KleinpaketLegacy',
        '78' => 'PaeckchenMMitSendungsverfolgung',
        '69' => 'PaketLightIntNonBoxableOutbound',
    ];

    $known = [];

    foreach (PostProductCodes::cases() as $product) {
        $known[$product->apiValue()] = $product->name;
    }

    $expected = $file + $offeredByPlc + $legacy;
    ksort($known);
    ksort($expected);

    expect($known)->toBe($expected);

    foreach (PostProductCodes::cases() as $product) {
        expect($product->isLegacy())->toBe(array_key_exists($product->apiValue(), $legacy), $product->name);
    }
});

it('reserves the name Kleinpaket and lists the legacy code 12 as KleinpaketLegacy', function (): void {
    expect(PostProductCodes::KleinpaketLegacy->value)->toBe(12)
        ->and(PostProductCodes::fromApiValue('12'))->toBe(PostProductCodes::KleinpaketLegacy)
        ->and(defined(PostProductCodes::class.'::Kleinpaket'))->toBeFalse()
        ->and(PostProductCodes::Kleinpaket2000->value)->toBe(96)
        ->and(PostProductCodes::Kleinpaket2000Plus->value)->toBe(16);
});

it('has no case for the removed product 66 and sends it as a raw code', function (): void {
    expect(defined(PostProductCodes::class.'::RetourpaketInternationalStandard'))->toBeFalse()
        ->and(PostProductCodes::tryFrom(66))->toBeNull()
        ->and(PostProductCodes::fromApiValue('66'))->toBeNull()
        ->and(ProductCode::from('66')->known())->toBeNull()
        ->and((string) ProductCode::from('66'))->toBe('66');
});

it('has a case for every additional service in the PLC mapping file', function (): void {
    // Code => case, in the order of the service sheet of the PLC mapping file; 047 is listed there but discontinued.
    $file = [
        '004' => 'Fragile',
        '006' => 'CashOnDelivery',
        '007' => 'TwentyFourHourService',
        '009' => 'ReturnReceipt',
        '011' => 'ValueShipment',
        '019' => 'DeliveryBy10Am',
        '022' => 'CashOnDeliveryInternational',
        '024' => 'FragileInternational',
        '025' => 'SaturdayExpress',
        '027' => 'SaturdayDelivery',
        '028' => 'MiddayExpress',
        '029' => 'FreeToPlaceOfUse',
        '045' => 'PersonalDelivery',
        '052' => 'PreferredPickupBranch',
        '053' => 'PreferredPickupStation',
        '054' => 'SenderNotification',
        '061' => 'NoPartialDelivery',
        '062' => 'Pallet',
        '063' => 'AdditionalInsurance',
        '065' => 'PosteRestante',
        '066' => 'POBox',
        '071' => 'ParcelInternationalFast',
        '072' => 'ShortStoragePeriod',
        '074' => 'LimitedQuantityDangerousGoods',
        '081' => 'ReusableBoxSmall',
        '082' => 'ReusableBoxMedium',
        '083' => 'ReusableBoxLarge',
        '116' => 'Fresh',
        '117' => 'LateDelivery',
        '118' => 'PreferredTimeWindow',
        '121' => 'RegisteredMail',
        '122' => 'PreferredNeighbor',
        '123' => 'PreferredDropLocation',
        '142' => 'ImmediateReturn',
        '143' => 'PreferredDay',
        '149' => 'PersonalDeliveryRegistered',
        '152' => 'RegisteredMailSimple',
        '153' => 'FormatP',
        '154' => 'FormatB',
        '179' => 'BusinessParcelStamp',
        '186' => 'NotificationWithoutDeliveryAttempt',
        '187' => 'SignatureRequired',
        '194' => 'CustomsClearanceDdp',
        '195' => 'IndividualExportDeclaration',
        '199' => 'ExportDeclaration',
        '200' => 'IndividualImportDeclaration',
        '201' => 'PostPay',
        '202' => 'Eco',
        '204' => 'DirectDelivery',
        '205' => 'SundayDelivery',
        '206' => 'AnonymizedLabel',
        '207' => 'CustomsClearancePddp',
        '209' => 'PickupStationRedirectionBlock',
    ];

    expect(catalogOf(Features::class))->toBe($file);
});

it('has no case for the discontinued services 020 and 047 and sends them as raw codes', function (string $code, string $case): void {
    expect(defined(Features::class.'::'.$case))->toBeFalse()
        ->and(Features::tryFrom($code))->toBeNull()
        ->and(FeatureCode::from($code)->known())->toBeNull()
        ->and((string) FeatureCode::from($code))->toBe($code);
})->with([
    'Wunschtermin' => ['020', 'PreferredDate'],
    'Vertragssendung persönlich' => ['047', 'ContractPersonalDelivery'],
]);

it('has a case for every printer language in the PLC mapping file and none for PDFZPL2', function (): void {
    expect(catalogOf(PrinterLanguages::class))->toBe([
        'ZPL2' => 'ZPL2',
        'PDF' => 'PDF',
        'JPEG' => 'JPEG',
        'GIF' => 'GIF',
        'PNG' => 'PNG',
        'None' => 'None',
    ])->and(PrinterLanguages::tryFrom('PDFZPL2'))->toBeNull();
});

it('has a case for every entry of the PLC lists', function (string $enum, array $file): void {
    expect(catalogOf($enum))->toBe($file);
})->with([
    'label sizes' => [LabelSizes::class, ['100x150' => 'SHORT', '100x200' => 'LONG']],
    'paper layouts' => [PaperLayouts::class, ['2xA5inA4' => 'A5T', 'A5' => 'A5', 'A4' => 'A4', '100x150' => 'SHORT', '100x200' => 'LONG']],
    'encodings' => [PrinterEncoding::class, ['UTF-8' => 'UTF', 'WINDOWS-1252' => 'WINDOWS']],
    'business document types' => [BusinessDocumentTypes::class, [
        'Receipt' => 'Receipt',
        'InternationalCODMoneyOrder' => 'InternationalCODMoneyOrder',
        'ParcelRegistrationCard' => 'ParcelRegistrationCard',
        'CustomsDeclaration' => 'CustomsDeclaration',
    ]],
    // Option 4 "Umleiten zu Adresse" is listed, but the PLC changelog 1.7 removed it.
    'return options' => [ReturnOptions::class, ['1' => 'Instant', '2' => 'AfterDays', '3' => 'Obsolete']],
    'return routes' => [ReturnPaths::class, ['1' => 'LandSea', '2' => 'Air']],
    'units' => [Units::class, [
        'BE' => 'Buendel',
        'BL' => 'BallenVerdichtet',
        'BN' => 'BallenKomprimiert',
        'BO' => 'ZylindrischeFlasche',
        'BR' => 'Balken',
        'BX' => 'Schachtel',
        'DMT' => 'Dezimeter',
        'FTQ' => 'Quadratfuss',
        'GRM' => 'Gramm',
        'KGM' => 'Kilogramm',
        'KTM' => 'Kilometer',
        'MTQ' => 'Kubikmeter',
        'MTR' => 'Meter',
        'PCE' => 'Stueck',
        'SA' => 'Sack',
    ]],
    'customs options' => [CustomsOptions::class, [
        '1' => 'VerkaufVonWaren',
        '2' => 'Geschenk',
        '3' => 'Dokumente',
        '4' => 'Warenmuster',
        '5' => 'Rueckwaren',
        '6' => 'Anderes',
    ]],
    'document types' => [DocumentTypes::class, ['3' => 'Invoice', '4' => 'CertificateOfOrigin', '6' => 'ExportLicense', '15' => 'Waybill']],
    'pickup location types' => [PickupLocationTypes::class, ['PersonalHandover' => 'PersonalHandover', 'Secure' => 'Secure']],
    'secure pickup location types' => [SecurePickupLocationTypes::class, [
        '1' => 'FrontDoor',
        '2' => 'ApartmentDoor',
        '3' => 'Mailbox',
        '4' => 'Garage',
        '5' => 'BehindFence',
        '6' => 'Other',
    ]],
]);

it('has a case for exactly the operations of the PLC service', function (): void {
    expect(catalogOf(ServiceMethods::class))->toBe([
        'ImportShipment' => 'ImportShipment',
        'ImportShipmentAndGenerateBarcode' => 'ImportShipmentAndGenerateBarcode',
        'ImportShipmentReturnImage' => 'ImportShipmentReturnImage',
        'ImportShipmentForce' => 'ImportShipmentForce',
        'ImportAddress' => 'ImportAddress',
        'PerformEndOfDay' => 'PerformEndOfDay',
        'PerformEndOfDaySelect' => 'PerformEndOfDaySelect',
        'CancelShipments' => 'CancelShipments',
        'GetAllowedServicesForCountry' => 'GetAllowedServicesForCountry',
        'GetAvailableTimeWindowsForPickupOrder' => 'GetAvailableTimeWindowsForPickupOrder',
        'ImportPickupOrderBusiness' => 'ImportPickupOrderBusiness',
        'CancelPickupOrder' => 'CancelPickupOrder',
        'BuildGroupageShipment' => 'BuildGroupageShipment',
        'CompleteGroupageShipment' => 'CompleteGroupageShipment',
    ])
        ->and(ServiceMethods::tryFrom('ImportPickupOrder'))->toBeNull()
        ->and(class_exists('AlexanderPoellmann\\LaravelPostPlc\\DataTransferObjects\\Requests\\ImportPickupOrderRequest'))->toBeFalse();
});

it('accepts forward compatible raw product and feature codes', function (): void {
    expect(ProductCode::from('NEW-PRODUCT')->known())->toBeNull()
        ->and((string) ProductCode::from('NEW-PRODUCT'))->toBe('NEW-PRODUCT')
        ->and(FeatureCode::from('999')->known())->toBeNull()
        ->and((string) FeatureCode::from('999'))->toBe('999')
        ->and((string) ProductCode::from(1))->toBe('01')
        ->and((string) FeatureCode::from(4))->toBe('004');
});
