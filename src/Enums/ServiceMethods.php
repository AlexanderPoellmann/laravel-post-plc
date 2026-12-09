<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Enums;

enum ServiceMethods: string
{
    case ImportShipment = 'ImportShipment';
    case ImportShipmentAndGenerateBarcode = 'ImportShipmentAndGenerateBarcode';
    case ImportShipmentReturnImage = 'ImportShipmentReturnImage';
    case ImportShipmentForce = 'ImportShipmentForce';
    case ImportAddress = 'ImportAddress';
    case PerformEndOfDay = 'PerformEndOfDay';
    case PerformEndOfDaySelect = 'PerformEndOfDaySelect';
    case CancelShipments = 'CancelShipments';
    case GetAllowedServicesForCountry = 'GetAllowedServicesForCountry';
    case GetAvailableTimeWindowsForPickupOrder = 'GetAvailableTimeWindowsForPickupOrder';
    case ImportPickupOrderBusiness = 'ImportPickupOrderBusiness';
    case CancelPickupOrder = 'CancelPickupOrder';
    case BuildGroupageShipment = 'BuildGroupageShipment';
    case CompleteGroupageShipment = 'CompleteGroupageShipment';

    /**
     * Whether a successful call creates a shipment, so that a response the
     * package cannot read throws PlcResponseException instead of inviting a
     * resend.
     */
    public function createsShipment(): bool
    {
        return match ($this) {
            self::ImportShipment,
            self::ImportShipmentAndGenerateBarcode,
            self::ImportShipmentReturnImage,
            self::ImportShipmentForce,
            self::CompleteGroupageShipment => true,
            default => false,
        };
    }

    /**
     * Whether the operation only reads from PLC and changes nothing there,
     * so that a call with an `Unknown` outcome can be resent without a side
     * effect.
     */
    public function isReadOnly(): bool
    {
        return match ($this) {
            self::GetAllowedServicesForCountry,
            self::GetAvailableTimeWindowsForPickupOrder => true,
            default => false,
        };
    }
}
