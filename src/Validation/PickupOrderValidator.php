<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Validation;

use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\PickupOrderRow;
use AlexanderPoellmann\LaravelPostPlc\Enums\PickupLocationTypes;
use AlexanderPoellmann\LaravelPostPlc\Enums\SecurePickupLocationTypes;
use AlexanderPoellmann\LaravelPostPlc\Support\PlcDateTime;

final class PickupOrderValidator
{
    private const string DATETIME_PATTERN = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/D';

    /** PickupOrderRow Reference1 and Reference2: Text, 100 characters. */
    private const int REFERENCE_MAX_LENGTH = 100;

    public function __construct(private readonly AddressValidator $addressValidator = new AddressValidator) {}

    public function validate(PickupOrderRow $order): ValidationResult
    {
        $result = $this->addressValidator->validate($order->PickupAddress, 'PickupAddress');

        $date = $order->PickupDateTimeWindow->Date;

        if (preg_match(self::DATETIME_PATTERN, $date) !== 1 || ! PlcDateTime::isValid($date)) {
            $result->add('10089', 'PickupDateTimeWindow.Date', 'PickupDateTimeWindow.Date must be a date in the format Y-m-d\\TH:i:s, e.g. 2026-12-09T00:00:00.');
        }

        // PickupDateTimeWindowRow is shared with Post's answers, where both may be nil; a request needs them.
        foreach (['TimeFrom' => $order->PickupDateTimeWindow->TimeFrom, 'TimeTo' => $order->PickupDateTimeWindow->TimeTo] as $field => $value) {
            if ($value === null || trim($value) === '') {
                $result->add('10089', 'PickupDateTimeWindow.'.$field, sprintf('PickupDateTimeWindow.%s is required.', $field));
            }
        }

        if ($order->NumberOfPackages !== null && $order->NumberOfPackages < 1) {
            $result->add('10090', 'NumberOfPackages', 'NumberOfPackages must be a positive whole number.');
        }

        foreach ($order->ShipmentNumberList ?? [] as $index => $number) {
            if (trim((string) $number) === '') {
                $result->add('10090', sprintf('ShipmentNumberList.%s', $index), 'A shipment number in ShipmentNumberList may not be empty.');
            }
        }

        if ($order->PickupLocationType === PickupLocationTypes::Secure && $order->SecurePickupLocationType === null) {
            $result->add('10093', 'SecurePickupLocationType', 'SecurePickupLocationType is required for secure pickup.');
        }

        if ($order->PickupLocationType === PickupLocationTypes::PersonalHandover && $order->SecurePickupLocationType !== null) {
            $result->add('10093', 'SecurePickupLocationType', 'SecurePickupLocationType must be omitted for personal handover.');
        }

        if ($order->SecurePickupLocationType === SecurePickupLocationTypes::Other
            && ($order->OtherSecurePickupLocation === null || trim($order->OtherSecurePickupLocation) === '')) {
            $result->add('10094', 'OtherSecurePickupLocation', 'OtherSecurePickupLocation is required when the secure pickup location is Other.');
        }

        if (! $order->AcceptTermsAndConditions) {
            $result->add('10096', 'AcceptTermsAndConditions', 'The pickup service terms and conditions must be accepted.');
        }

        if (trim($order->ContactPersonName) === '') {
            $result->add('pickup.contact_required', 'ContactPersonName', 'ContactPersonName is required.');
        }

        foreach (['Reference1' => $order->Reference1, 'Reference2' => $order->Reference2] as $field => $value) {
            if ($value !== null && mb_strlen($value) > self::REFERENCE_MAX_LENGTH) {
                $result->add('pickup.reference_too_long', $field, sprintf('%s may not exceed %d characters.', $field, self::REFERENCE_MAX_LENGTH));
            }
        }

        return $result;
    }
}
