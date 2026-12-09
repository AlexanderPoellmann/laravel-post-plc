<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\DataTransferObjects;

use AlexanderPoellmann\LaravelPostPlc\Casts\SoapCollectionCast;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

/** Post's answer to GetAvailableTimeWindowsForPickupOrder (GetAvailableTimeWindowsForPickupOrderResponse). */
class GetAvailableTimeWindowsForPickupOrderResult extends Data
{
    /** @param  DataCollection<int, PickupDateTimeWindowRow>|null  $GetAvailableTimeWindowsForPickupOrderResult */
    public function __construct(
        #[WithCast(SoapCollectionCast::class, 'PickupDateTimeWindowRow')]
        #[DataCollectionOf(PickupDateTimeWindowRow::class)]
        public readonly ?DataCollection $GetAvailableTimeWindowsForPickupOrderResult,
        public readonly ?string $errorCode,
        public readonly ?string $errorMessage,
    ) {}
}
