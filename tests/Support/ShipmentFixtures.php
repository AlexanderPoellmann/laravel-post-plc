<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tests\Support;

use AlexanderPoellmann\LaravelPostPlc\Classes\Address;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\AddressRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\PrinterRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\Requests\CompleteGroupageShipmentRequest;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ShipmentGroupageCompletionRow;
use AlexanderPoellmann\LaravelPostPlc\Enums\LabelSizes;
use AlexanderPoellmann\LaravelPostPlc\Enums\PaperLayouts;
use AlexanderPoellmann\LaravelPostPlc\Enums\PostProductCodes;
use AlexanderPoellmann\LaravelPostPlc\Enums\PrinterEncoding;
use AlexanderPoellmann\LaravelPostPlc\Enums\PrinterLanguages;
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\LaravelPostPlc;
use AlexanderPoellmann\LaravelPostPlc\Returns\ReturnLabelService;
use AlexanderPoellmann\LaravelPostPlc\Returns\ReturnShipmentFactory;
use AlexanderPoellmann\LaravelPostPlc\Shipping\PostPlcShippingAdapter;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\ContractData;
use AlexanderPoellmann\Shipping\Data\Address as ShippingAddress;
use AlexanderPoellmann\Shipping\Data\Parcel;
use AlexanderPoellmann\Shipping\Data\Shipment;
use Closure;
use InvalidArgumentException;

final class ShipmentFixtures
{
    public static function address(string $country = 'AT', bool $withContact = false): AddressRow
    {
        $address = (new Address)
            ->name('Example GmbH')
            ->street('Main Street 1')
            ->postCode('1010')
            ->city('Example City')
            ->countryCode($country);

        if ($withContact) {
            $address->phone('+431234567')->email('shipping@example.com');
        }

        return $address->get();
    }

    /**
     * A call of a shipment-creating entry point: adapter, createLabel(),
     * createQr(), request() or request() for CompleteGroupageShipment.
     */
    public static function entryPointCall(string $entry): Closure
    {
        $returnShipment = static fn () => app(ReturnShipmentFactory::class)->fromAddresses(self::address('AT', true), self::address('AT', true));

        return match ($entry) {
            'adapter' => static fn () => app(PostPlcShippingAdapter::class)
                ->forProduct(PostProductCodes::PaketOesterreich)
                ->createShipment(new Shipment(
                    sender: new ShippingAddress('Musterabsender GmbH', 'Musterstraße', '1010', 'Wien', 'AT', houseNumber: '1', email: 'versand@example.com'),
                    recipient: new ShippingAddress('Musterempfänger', 'Musterstraße', '1030', 'Wien', 'AT', houseNumber: '2', phone: '+43 1 0000000'),
                    parcels: [new Parcel(1200)],
                    reference: 'ORDER-1',
                )),
            'createLabel()' => static fn () => app(ReturnLabelService::class)->createLabel($returnShipment()),
            'createQr()' => static fn () => app(ReturnLabelService::class)->createQr($returnShipment()),
            'request()' => static fn () => app(LaravelPostPlc::class)->request(ServiceMethods::ImportShipment, ContractData::minimalShipment(), asRow: true),
            'request() for CompleteGroupageShipment' => static function () {
                $configuration = app(LaravelPostPlc::class)->configuration();

                return app(LaravelPostPlc::class)->request(ServiceMethods::CompleteGroupageShipment, new CompleteGroupageShipmentRequest(
                    clientID: $configuration->clientId,
                    orgUnitID: $configuration->orgUnitId,
                    orgUnitGuid: $configuration->orgUnitGuid,
                    row: new ShipmentGroupageCompletionRow('DE', PostProductCodes::PaketPremiumInternational, new PrinterRow(
                        LanguageID: PrinterLanguages::PDF,
                        LabelFormatID: LabelSizes::LONG,
                        PaperLayoutID: PaperLayouts::A5T,
                        Encoding: PrinterEncoding::UTF,
                    )),
                ));
            },
            default => throw new InvalidArgumentException(sprintf('Unknown entry point [%s].', $entry)),
        };
    }
}
