<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;

it('says which operations create a shipment', function (ServiceMethods $method, bool $createsShipment): void {
    expect($method->createsShipment())->toBe($createsShipment);
})->with([
    'ImportShipment' => [ServiceMethods::ImportShipment, true],
    'ImportShipmentAndGenerateBarcode' => [ServiceMethods::ImportShipmentAndGenerateBarcode, true],
    'ImportShipmentReturnImage' => [ServiceMethods::ImportShipmentReturnImage, true],
    'ImportShipmentForce' => [ServiceMethods::ImportShipmentForce, true],
    'CompleteGroupageShipment' => [ServiceMethods::CompleteGroupageShipment, true],
    'ImportAddress' => [ServiceMethods::ImportAddress, false],
    'PerformEndOfDay' => [ServiceMethods::PerformEndOfDay, false],
    'PerformEndOfDaySelect' => [ServiceMethods::PerformEndOfDaySelect, false],
    'CancelShipments' => [ServiceMethods::CancelShipments, false],
    'GetAllowedServicesForCountry' => [ServiceMethods::GetAllowedServicesForCountry, false],
    'GetAvailableTimeWindowsForPickupOrder' => [ServiceMethods::GetAvailableTimeWindowsForPickupOrder, false],
    'ImportPickupOrderBusiness' => [ServiceMethods::ImportPickupOrderBusiness, false],
    'CancelPickupOrder' => [ServiceMethods::CancelPickupOrder, false],
    'BuildGroupageShipment' => [ServiceMethods::BuildGroupageShipment, false],
]);

it('says which operations only read from Post', function (ServiceMethods $method, bool $isReadOnly): void {
    expect($method->isReadOnly())->toBe($isReadOnly);
})->with([
    'ImportShipment' => [ServiceMethods::ImportShipment, false],
    'ImportShipmentAndGenerateBarcode' => [ServiceMethods::ImportShipmentAndGenerateBarcode, false],
    'ImportShipmentReturnImage' => [ServiceMethods::ImportShipmentReturnImage, false],
    'ImportShipmentForce' => [ServiceMethods::ImportShipmentForce, false],
    'CompleteGroupageShipment' => [ServiceMethods::CompleteGroupageShipment, false],
    'ImportAddress' => [ServiceMethods::ImportAddress, false],
    'PerformEndOfDay' => [ServiceMethods::PerformEndOfDay, false],
    'PerformEndOfDaySelect' => [ServiceMethods::PerformEndOfDaySelect, false],
    'CancelShipments' => [ServiceMethods::CancelShipments, false],
    'GetAllowedServicesForCountry' => [ServiceMethods::GetAllowedServicesForCountry, true],
    'GetAvailableTimeWindowsForPickupOrder' => [ServiceMethods::GetAvailableTimeWindowsForPickupOrder, true],
    'ImportPickupOrderBusiness' => [ServiceMethods::ImportPickupOrderBusiness, false],
    'CancelPickupOrder' => [ServiceMethods::CancelPickupOrder, false],
    'BuildGroupageShipment' => [ServiceMethods::BuildGroupageShipment, false],
]);

it('lists exactly five of the 14 operations as shipment-creating', function (): void {
    expect(ServiceMethods::cases())->toHaveCount(14)
        ->and(array_values(array_map(
            static fn (ServiceMethods $method): string => $method->value,
            array_filter(ServiceMethods::cases(), static fn (ServiceMethods $method): bool => $method->createsShipment()),
        )))->toBe(['ImportShipment', 'ImportShipmentAndGenerateBarcode', 'ImportShipmentReturnImage', 'ImportShipmentForce', 'CompleteGroupageShipment']);
});
