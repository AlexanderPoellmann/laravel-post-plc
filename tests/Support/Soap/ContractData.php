<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap;

use AlexanderPoellmann\LaravelPostPlc\Classes\Address;
use AlexanderPoellmann\LaravelPostPlc\Classes\Collo;
use AlexanderPoellmann\LaravelPostPlc\Classes\Shipment;
use AlexanderPoellmann\LaravelPostPlc\Configuration\PlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\AddressRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ColloArticleRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ColloCodeRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\FeatureRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ShipmentDocumentEntry;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ShipmentRow;
use AlexanderPoellmann\LaravelPostPlc\Enums\BusinessDocumentTypes;
use AlexanderPoellmann\LaravelPostPlc\Enums\CustomsOptions;
use AlexanderPoellmann\LaravelPostPlc\Enums\DocumentTypes;
use AlexanderPoellmann\LaravelPostPlc\Enums\Features;
use AlexanderPoellmann\LaravelPostPlc\Enums\LabelSizes;
use AlexanderPoellmann\LaravelPostPlc\Enums\PaperLayouts;
use AlexanderPoellmann\LaravelPostPlc\Enums\PostProductCodes;
use AlexanderPoellmann\LaravelPostPlc\Enums\PrinterEncoding;
use AlexanderPoellmann\LaravelPostPlc\Enums\PrinterLanguages;
use AlexanderPoellmann\LaravelPostPlc\Enums\ReturnOptions;
use AlexanderPoellmann\LaravelPostPlc\Enums\ReturnPaths;
use AlexanderPoellmann\LaravelPostPlc\Enums\Units;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Fictional, fully populated request data for the wire contract tests.
 */
final class ContractData
{
    public static function configuration(): PlcConfiguration
    {
        return PlcConfiguration::fromConfig();
    }

    /** An address with every field the package can send. */
    public static function fullAddress(string $suffix = 'A', string $country = 'AT'): AddressRow
    {
        return (new Address)
            ->id("ADDR-{$suffix}")
            ->name("Musterfirma {$suffix} GmbH", 'Versand', 'Max Mustermann', 'Lager 2')
            ->route('Musterstraße')
            ->streetNumber('1/2/3')
            ->extra('Stiege 4')
            ->postCode('1010')
            ->city('Wien')
            ->countryCode($country)
            ->phone('+43 1 0000000')
            ->phoneAlt('+43 1 0000000')
            ->fax('+43 1 0000000')
            ->email("versand-{$suffix}@example.com")
            ->website('https://example.com')
            ->vatId('ATU00000000')
            ->eori('AT000000000000000')
            ->taxNumber('00-000/0000')
            ->authorizedExporterIdentificationNumber('AT/000/0000/0000')
            ->customsDutyAccountNumber('DUTY-0000')
            ->customsTaxAccountNumber('TAX-0000')
            ->provinceCode('AT-9')
            ->get();
    }

    public static function minimalAddress(string $name = 'Musterempfänger'): AddressRow
    {
        return (new Address)
            ->name($name)
            ->street('Musterstraße 1')
            ->postCode('1010')
            ->city('Wien')
            ->countryCode('AT')
            ->get();
    }

    /** A shipment row with every field the package supports. */
    public static function fullShipment(): ShipmentRow
    {
        return (new Shipment(self::configuration()))
            ->using(PostProductCodes::PaketPremiumInternational)
            ->withPrinter(PrinterLanguages::PDF, LabelSizes::LONG, PaperLayouts::A5T, PrinterEncoding::UTF)
            ->withNumber('SHIPMENT-0001')
            ->costCenter('COST-0001')
            ->shippingWindow(new DateTimeImmutable('2025-01-31 12:00:00', new DateTimeZone('UTC')), '2025-01-31 18:00')
            ->from(self::fullAddress('Absender'))
            ->to(self::fullAddress('Empfaenger', 'CH'))
            ->importer(self::fullAddress('Importeur', 'CH'))
            ->alternativeReturnAddress(self::fullAddress('Retoure'))
            ->shipperReferences('REF-0001', 'REF-0002')
            ->referenceBarcodeType('C')
            ->deliveryInstruction('Bitte beim Nachbarn abgeben')
            ->movementReferenceNumber('00ATMRN0000000000')
            ->customsDescription('Musterwaren')
            ->createReturnShipment(true)
            ->errorLabel(false)
            ->returnMode(ReturnOptions::AfterDays, 14)
            ->returnPath(ReturnPaths::Air)
            ->parcels([
                (new Collo)
                    ->weight(2.5)
                    ->length(40)
                    ->width(30)
                    ->height(20)
                    ->codes([
                        new ColloCodeRow('1000000000000000000001', 213, 'OEPAG-DEF'),
                        new ColloCodeRow('CC000000001AT', 1, 'OEPAG-DEF'),
                        new ColloCodeRow('REF-COLLO-0001', 900),
                    ])
                    ->articles([
                        new ColloArticleRow(
                            ArticleNumber: 'ART-0001',
                            ArticleName: 'Musterartikel',
                            Quantity: 2,
                            UnitID: Units::Schachtel,
                            HSTariffNumber: '95030000',
                            CountryOfOriginID: 'AT',
                            ValueOfGoodsPerUnit: 19.9,
                            CurrencyID: 'EUR',
                            ConsumerUnitNetWeight: 0.4,
                            CustomsOptionID: CustomsOptions::VerkaufVonWaren,
                            DeclarationOfOrigin: true,
                            ColloNumberOriginExport: 'EXPORT-0001',
                        ),
                        ColloArticleRow::documents('Musterdokumente', 'ART-0002'),
                    ])
                    ->get(),
                (new Collo)
                    ->weight(1)
                    ->length(20)
                    ->width(20)
                    ->height(10)
                    ->codes([
                        new ColloCodeRow('1000000000000000000002', 213, 'OEPAG-DEF'),
                        new ColloCodeRow('CC000000002AT', 1),
                    ])
                    ->articles([
                        ColloArticleRow::goods('Zweiter Musterartikel', 1, Units::Stueck, 95030000, 'de', 5.5, 'eur', 0.2, articleNumber: 'ART-0003'),
                    ])
                    ->get(),
            ])
            ->withFeatures([
                FeatureRow::cashOnDeliveryInternational(49.9, 'eur', 'AT000000000000000000', 'MUSTATWWXXX', 'Max Mustermann', 'ZAHLUNG-0001'),
                new FeatureRow(Features::AdditionalInsurance, '1000', 'EUR', 'Wert3', 'Wert4', 'Zusatzversicherung'),
                FeatureRow::make(Features::PreferredNeighbor, 'Erika Musterfrau', 'Musterstraße 3', 'Tür 4', 'Hof'),
                FeatureRow::make(Features::PostPay, '49.9', 'EUR', 'Musterfirma GmbH', 'ORDER-0001', '2025-01-31'),
            ])
            ->shipmentDocuments([
                ShipmentDocumentEntry::from([
                    'DocumentID' => DocumentTypes::Invoice,
                    'Quantity' => 2,
                    'Number' => 'INV-0001',
                    'ID' => 1,
                    'ShipmentID' => 2,
                    'DocumentDate' => '2025-01-31',
                    'Comment' => 'Rechnung',
                    'HasDocumentChanged' => false,
                    'MultimediaContent' => 'JVBERi0xLjQK',
                    'MultimediaFileName' => 'rechnung.pdf',
                    'Reference1' => 'DOC-REF-1',
                    'Reference2' => 'DOC-REF-2',
                    'Reference3' => 'DOC-REF-3',
                    'ThirdPartyType' => 'Invoice',
                    'Operation' => 'Insert',
                ]),
                new ShipmentDocumentEntry(DocumentID: DocumentTypes::CertificateOfOrigin, Quantity: 1, Number: 'COO-0001'),
            ])
            ->requestBusinessDocuments([BusinessDocumentTypes::CustomsDeclaration, BusinessDocumentTypes::Receipt])
            ->get();
    }

    public static function minimalShipment(): ShipmentRow
    {
        return (new Shipment(self::configuration()))
            ->using(PostProductCodes::PaketOesterreich)
            ->withPrinter()
            ->from(self::minimalAddress('Musterabsender'))
            ->to(self::minimalAddress())
            ->parcels([(new Collo)->weight(1)->get()])
            ->get();
    }
}
